<?php
declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\DishVisibilityInterface;
use App\Delivery\Repositories\SchemaOnce;
use App\Infrastructure\Database;
use PDOException;

/**
 * Timed dish stops from the staff screen of the Mini App («Стоп-лист»).
 *
 *   courier     — only the courier menu of the Mini App drops the dish; Poster untouched.
 *   not_cooking — the dish is hidden on the Poster register (and so everywhere),
 *                 and shown again when the stop ends (cron or «Снять стоп»).
 *
 * Rows are the audit log: a stop is never deleted, ending it early only moves
 * until_ts to now (ended_by says who). restored_ts marks a not_cooking stop
 * whose dish is back on the register; until then the cron keeps retrying.
 */
final class DishStopService
{
    public const DURATIONS = [15,30,60,120,240,480,1440];
    public const MODES = ['courier' => 'Не доставляем', 'not_cooking' => 'Не готовим'];

    public function __construct(
        private readonly Database $db,
        private readonly ?DishVisibilityInterface $pos = null,
        /** Called after a stop is placed or taken off (redraws the kitchen board). */
        private readonly ?\Closure $onChange = null,
    ) {}

    /** @return array<int,array{dish_id:int|string,dish_name:string,mode:string,until_ts:int|string}> active now, soonest end first */
    public function activeList(): array
    {
        return $this->read('dish_id, dish_name, mode, until_ts', 'WHERE until_ts>? ORDER BY until_ts', [time()]);
    }

    private function changed(): void
    {
        if ($this->onChange === null) return;
        try { ($this->onChange)(); } catch (\Throwable) {} // the board is a courtesy; the stop is already saved
    }

    public static function allowed(array $row): bool
    {
        if (trim((string)($row['telegram_username'] ?? '')) === '') return false;
        $p = json_decode((string)($row['permissions_json'] ?? ''), true);
        return is_array($p) && (!empty($p['admin']) || !empty($p['stoplist']) || !empty($p['telegram_ack']) || !empty($p['exclude_toggle']));
    }

    public function canTelegram(string $username): bool
    {
        $username = strtolower(ltrim(trim($username), '@'));
        if ($username === '') return false;
        $t = $this->db->t('users');
        $row = $this->db->query("SELECT telegram_username,permissions_json FROM {$t} WHERE telegram_username=? LIMIT 1", [$username])->fetch();
        return is_array($row) && self::allowed($row);
    }

    public static function validate(string $mode, int $duration, string $reason): string
    {
        if (!isset(self::MODES[$mode])) throw new \InvalidArgumentException('Выберите, где остановить блюдо.');
        if (!in_array($duration, self::DURATIONS, true)) throw new \InvalidArgumentException('Выберите срок возобновления.');
        $reason = trim($reason);
        if (!preg_match('/\A(?=.{1,500}\z).*\S/su', $reason)) throw new \InvalidArgumentException('Введите причину от 1 до 500 символов.');
        return $reason;
    }

    public function posConnected(): bool
    {
        return $this->pos !== null;
    }

    private function table(): string
    {
        return $this->db->t('delivery_courier_holds');
    }

    /** An absent table on first install means no stops. Other DB errors must not silently bypass a hold. */
    private function read(string $fields, string $tail, array $params): array
    {
        try { return $this->db->query("SELECT {$fields} FROM {$this->table()} {$tail}", $params)->fetchAll(); }
        catch (PDOException $e) { if ($e->getCode() === '42S02') return []; throw $e; }
    }

    /**
     * Dishes off right now.
     * @return array{delivery:int[], all:int[]} delivery — off the courier menu (both modes); all — not cooked at all
     */
    public function active(): array
    {
        $rows = $this->read('DISTINCT dish_id, mode', 'WHERE until_ts>?', [time()]);
        $delivery = $all = [];
        foreach ($rows as $r) {
            $delivery[(int)$r['dish_id']] = true;
            if (($r['mode'] ?? 'courier') === 'not_cooking') $all[(int)$r['dish_id']] = true;
        }
        return ['delivery' => array_keys($delivery), 'all' => array_keys($all)];
    }

    /** @return int[] off the courier menu */
    public function activeIds(): array
    {
        return $this->active()['delivery'];
    }

    private const FIELDS = 'id, dish_id, dish_name, actor, reason, started_ts, until_ts, mode, ended_by, restored_ts, restore_error';

    public function history(): array
    {
        return $this->read(self::FIELDS, 'ORDER BY id DESC LIMIT 70', []);
    }

    /** Stops in force now, newest first. */
    public function activeRows(): array
    {
        return $this->read(self::FIELDS, 'WHERE until_ts>? ORDER BY id DESC', [time()]);
    }

    /**
     * Finished stops, newest first, a page at a time: $beforeId — the last id
     * of the previous page; $since — only those that ended after this moment.
     */
    public function endedPage(?int $beforeId, int $limit, int $since = 0): array
    {
        $limit = max(1, min(50, $limit));
        $where = 'WHERE until_ts<=? AND until_ts>?' . ($beforeId !== null ? ' AND id<?' : '');
        $params = [time(), $since];
        if ($beforeId !== null) $params[] = $beforeId;
        return $this->read(self::FIELDS, $where . ' ORDER BY id DESC LIMIT ' . $limit, $params);
    }

    /**
     * @throws \InvalidArgumentException a wrong request (shown to the manager as is)
     * @throws \RuntimeException Poster refused; nothing stays hidden
     */
    public function add(int $id, string $name, string $actor, string $mode, int $minutes, string $reason, string $requestId): void
    {
        $reason = self::validate($mode, $minutes, $reason);
        if ($id < 1 || trim($name) === '' || !preg_match('/^[a-f0-9]{32}$/D', $requestId)) throw new \InvalidArgumentException('Обновите страницу и выберите блюдо.');
        $this->ensureSchema();
        $now = time();

        if ($mode === 'not_cooking') {
            if ($this->pos === null) throw new \InvalidArgumentException('Касса Poster не подключена.');
            if ($this->read('id', 'WHERE request_id=?', [$requestId])) return; // a retry of a stop already placed
            if ($this->read('id', "WHERE dish_id=? AND mode='not_cooking' AND until_ts>?", [$id, $now])) {
                throw new \InvalidArgumentException('Это блюдо уже на стопе «Не готовим». Снимите старый стоп, чтобы поставить новый.');
            }
            $state = $this->pos->state($id);
            if (!$state['dish']) throw new \InvalidArgumentException('«Не готовим» работает только для тех. карт. Эту позицию остановите в Poster вручную.');
            if (!$state['visible']) throw new \InvalidArgumentException('Блюдо уже скрыто в кассе Poster.');
        }

        // A retry retains the first actor, reason and expiry — no second audit event or extension.
        $ins = $this->db->query("INSERT INTO {$this->table()} (request_id,dish_id,dish_name,actor,reason,started_ts,until_ts,mode) VALUES (?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE request_id=request_id", [$requestId,$id,$name,$actor,$reason,$now,$now+$minutes*60,$mode]);
        if ($ins->rowCount() !== 1) return; // a retry
        if ($mode !== 'not_cooking') { $this->changed(); return; }

        try {
            $this->pos->setVisible($id, false);
        } catch (\Throwable $e) {
            // End it at once: the cron shows the dish again in case the hide half-applied.
            $this->db->query("UPDATE {$this->table()} SET until_ts=?, ended_by=?, restore_error=? WHERE request_id=?",
                [$now, 'ошибка Poster', mb_substr($e->getMessage(), 0, 250), $requestId]);
            throw new \RuntimeException('Poster не скрыл блюдо: ' . $e->getMessage(), 0, $e);
        }
        $this->changed();
    }

    /** «Снять стоп»: ends an active stop now; a not_cooking dish is shown on the register right away. */
    public function end(int $holdId, string $actor): void
    {
        $now = time();
        $rows = $this->read('id, mode', 'WHERE id=? AND until_ts>?', [$holdId, $now]);
        if (!$rows) throw new \InvalidArgumentException('Стоп уже закончился. Обновите страницу.');
        $this->db->query("UPDATE {$this->table()} SET until_ts=?, ended_by=? WHERE id=? AND until_ts>?", [$now, $actor, $holdId, $now]);
        if (($rows[0]['mode'] ?? '') === 'not_cooking') $this->restoreDue();
        $this->changed();
    }

    /**
     * Cron: shows on the register every not_cooking dish whose stop ended.
     * @return array{restored:int, failed:int}
     */
    public function restoreDue(): array
    {
        $out = ['restored' => 0, 'failed' => 0];
        if ($this->pos === null) return $out;
        $now = time();
        // Two days of retries; after that the error stays in the log for a human.
        foreach ($this->read('id, dish_id', "WHERE mode='not_cooking' AND restored_ts IS NULL AND until_ts<=? AND until_ts>? ORDER BY id", [$now, $now - 172800]) as $r) {
            $id = (int)$r['dish_id'];
            // A newer stop on the same dish keeps it hidden; this one is just closed.
            if (!$this->read('id', "WHERE dish_id=? AND mode='not_cooking' AND until_ts>?", [$id, $now])) {
                try {
                    $this->pos->setVisible($id, true);
                } catch (\Throwable $e) {
                    $this->db->query("UPDATE {$this->table()} SET restore_error=? WHERE id=?", [mb_substr($e->getMessage(), 0, 250), (int)$r['id']]);
                    $out['failed']++;
                    continue;
                }
            }
            $this->db->query("UPDATE {$this->table()} SET restored_ts=?, restore_error=NULL WHERE id=? AND restored_ts IS NULL", [$now, (int)$r['id']]);
            $out['restored']++;
        }
        return $out;
    }

    private function ensureSchema(): void
    {
        SchemaOnce::ensure($this->table(), __FILE__, function (): void {
            $t = $this->table();
            $this->db->query("CREATE TABLE IF NOT EXISTS {$t} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, request_id CHAR(32) NOT NULL UNIQUE,
                dish_id BIGINT UNSIGNED NOT NULL, dish_name VARCHAR(255) NOT NULL, actor VARCHAR(254) NOT NULL,
                reason VARCHAR(500) NOT NULL, started_ts BIGINT NOT NULL, until_ts BIGINT NOT NULL,
                mode VARCHAR(16) NOT NULL DEFAULT 'courier', ended_by VARCHAR(254) NULL,
                restored_ts BIGINT NULL, restore_error VARCHAR(255) NULL,
                INDEX active_holds(until_ts,dish_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // Tables made by the first (courier-only) version.
            $this->db->query("ALTER TABLE {$t}
                ADD COLUMN IF NOT EXISTS mode VARCHAR(16) NOT NULL DEFAULT 'courier',
                ADD COLUMN IF NOT EXISTS ended_by VARCHAR(254) NULL,
                ADD COLUMN IF NOT EXISTS restored_ts BIGINT NULL,
                ADD COLUMN IF NOT EXISTS restore_error VARCHAR(255) NULL");
        });
    }
}
