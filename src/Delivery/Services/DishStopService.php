<?php
declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\DishVisibilityInterface;
use App\Delivery\Repositories\SchemaOnce;
use App\Infrastructure\Database;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;

/**
 * Timed dish stops from the staff screen of the Mini App («Стоп-лист»).
 *
 *   courier     — only the courier menu of the Mini App drops the dish; Poster untouched.
 *   not_cooking — the dish is hidden on the Poster register (and so everywhere),
 *                 and shown again when the stop ends (cron or «Снять стоп»).
 *
 * Rows are the audit log: a stop is never deleted, ending it early only moves
 * until_ts to now (ended_by says who). restored_ts marks a POS expiry that
 * was handled, including those that keep the dish hidden for a different stop.
 */
final class DishStopService
{
    public const DURATIONS = [15,30,60,120,240,480,1440];
    public const MODES = ['courier' => 'Не доставляем', 'not_cooking' => 'Не готовим'];
    public const TIME_ZONE = 'Asia/Ho_Chi_Minh';
    private const POS_ERROR_ACTOR = 'ошибка Poster';
    private const POS_CONFIRMED = 0;
    private const POS_PENDING = 1;
    private const POS_UNVERIFIED = 2;

    public function __construct(
        private readonly Database $db,
        private readonly ?DishVisibilityInterface $pos = null,
        /** Called after a stop is placed or taken off (redraws the kitchen board). */
        private readonly ?\Closure $onChange = null,
        private readonly ?\Closure $clock = null,
    ) {}

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    public static function dateDeadline(string $date, int $now): int
    {
        if (!preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $date)) {
            throw new \InvalidArgumentException('Выберите будущую дату по времени Вьетнама.');
        }
        $when = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone(self::TIME_ZONE));
        if (!$when || $when->format('Y-m-d') !== $date || $when->getTimestamp() <= $now) {
            throw new \InvalidArgumentException('Выберите будущую дату по времени Вьетнама.');
        }
        return $when->getTimestamp();
    }

    /** @return array<int,array{dish_id:int|string,dish_name:string,mode:string,until_ts:int|string}> active now, soonest end first */
    public function activeList(): array
    {
        return $this->read('dish_id, dish_name, mode, until_ts', 'WHERE until_ts>? ORDER BY until_ts', [$this->now()]);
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
        return self::validateReason($reason);
    }

    private static function validateReason(string $reason): string
    {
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
        $rows = $this->read('DISTINCT dish_id, mode', 'WHERE until_ts>?', [$this->now()]);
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

    private const FIELDS = 'id, dish_id, dish_name, actor, reason, started_ts, until_ts, mode, ended_by, restored_ts, restore_error, revision';

    public function history(): array
    {
        $this->ensureSchema();
        return $this->read(self::FIELDS, 'ORDER BY id DESC LIMIT 70', []);
    }

    /** Stops in force now, newest first. */
    public function activeRows(): array
    {
        $this->ensureSchema();
        return $this->read(self::FIELDS, 'WHERE until_ts>? ORDER BY id DESC', [$this->now()]);
    }

    public function activeDishName(int $dishId): ?string
    {
        $rows = $this->read('dish_name', 'WHERE dish_id=? AND until_ts>? LIMIT 1', [$dishId, $this->now()]);
        return $rows[0]['dish_name'] ?? null;
    }

    /**
     * Finished stops, newest first, a page at a time: $beforeId — the last id
     * of the previous page; $since — only those that ended after this moment.
     */
    public function endedPage(?int $beforeId, int $limit, int $since = 0): array
    {
        $this->ensureSchema();
        $limit = max(1, min(50, $limit));
        $where = 'WHERE until_ts<=? AND until_ts>?' . ($beforeId !== null ? ' AND id<?' : '');
        $params = [$this->now(), $since];
        if ($beforeId !== null) $params[] = $beforeId;
        return $this->read(self::FIELDS, $where . ' ORDER BY id DESC LIMIT ' . $limit, $params);
    }

    /**
     * @throws \InvalidArgumentException a wrong request (shown to the manager as is)
     * @throws \RuntimeException Poster refused; nothing stays hidden
     */
    public function add(
        int $id, string $name, string $actor, string $mode, int $minutes, string $reason, string $requestId,
        ?string $date = null, bool $alsoCourier = false,
    ): void
    {
        if (!isset(self::MODES[$mode]) || ($alsoCourier && $mode !== 'not_cooking')) {
            throw new \InvalidArgumentException('Выберите, где остановить блюдо.');
        }
        $reason = $date === null ? self::validate($mode, $minutes, $reason) : self::validateReason($reason);
        if ($id < 1 || trim($name) === '' || !preg_match('/^[a-f0-9]{32}$/D', $requestId)) throw new \InvalidArgumentException('Обновите страницу и выберите блюдо.');
        $this->ensureSchema();
        $changed = $this->withDishLock($id, 5, function () use ($id, $name, $actor, $mode, $minutes, $reason, $requestId, $date, $alsoCourier): bool {
            $now = $this->now();
            $existing = $this->read('id, dish_id, mode, until_ts, ended_by, pos_state', 'WHERE request_id=?', [$requestId])[0] ?? null;
            if ($existing !== null) {
                if ((int)$existing['dish_id'] !== $id || $existing['mode'] !== $mode) {
                    throw new \InvalidArgumentException('Обновите страницу и выберите блюдо.');
                }
                if ($existing['ended_by'] === self::POS_ERROR_ACTOR) throw new \RuntimeException('Poster не скрыл блюдо.');
                return (int)$existing['pos_state'] === self::POS_PENDING && $this->pos !== null
                    && $this->finishPendingHide((int)$existing['id'], $id);
            }
            $until = $date === null ? $now + $minutes * 60 : self::dateDeadline($date, $now);
            if ($mode === 'not_cooking') {
                if ($this->pos === null) throw new \InvalidArgumentException('Касса Poster не подключена.');
                if ($this->hasKitchenStop($id, $now)) {
                    throw new \InvalidArgumentException('Это блюдо уже на стопе «Не готовим». Измените срок активного стопа.');
                }
                $state = $this->pos->state($id);
                if (!$state['dish']) throw new \InvalidArgumentException('«Не готовим» работает только для тех. карт. Эту позицию остановите в Poster вручную.');
                if (!$state['visible']) throw new \InvalidArgumentException('Блюдо уже скрыто в кассе Poster.');
                if ($until <= $this->now()) throw new \InvalidArgumentException('Срок уже прошёл. Выберите будущую дату.');
            }

            $courierKey = $alsoCourier ? substr(hash('sha256', 'courier:' . $requestId), 0, 32) : null;
            $added = $this->db->transaction(function () use ($requestId, $id, $name, $actor, $reason, $now, $until, $mode, $courierKey): bool {
                if (!$this->insert($requestId, $id, $name, $actor, $reason, $now, $until, $mode)) return false;
                if ($courierKey !== null && !$this->insert($courierKey, $id, $name, $actor, $reason, $now, $until, 'courier')) {
                    throw new \RuntimeException('Не удалось сохранить стоп доставки.');
                }
                return true;
            });
            if (!$added || $mode !== 'not_cooking') return $added;

            try {
                $this->pos->setVisible($id, false);
            } catch (\Throwable $e) {
                // Close both rows created by this request. Cron checks whether the hide took effect.
                $this->db->transaction(function () use ($requestId, $courierKey, $e): void {
                    foreach (array_filter([$requestId, $courierKey]) as $key) {
                        $this->db->query("UPDATE {$this->table()} SET until_ts=?, ended_by=?, restore_error=? WHERE request_id=?",
                            [$this->now(), self::POS_ERROR_ACTOR, mb_substr($e->getMessage(), 0, 250), $key]);
                    }
                });
                throw new \RuntimeException('Poster не скрыл блюдо: ' . $e->getMessage(), 0, $e);
            }
            $this->db->query("UPDATE {$this->table()} SET pos_state=? WHERE request_id=?", [self::POS_CONFIRMED, $requestId]);
            return true;
        });
        if ($changed) $this->changed();
    }

    private function insert(string $key, int $id, string $name, string $actor, string $reason, int $now, int $until, string $mode): bool
    {
        return $this->db->query("INSERT INTO {$this->table()} (request_id,dish_id,dish_name,actor,reason,started_ts,until_ts,mode,pos_state) VALUES (?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE request_id=request_id", [$key, $id, $name, $actor, $reason, $now, $until, $mode, $mode === 'not_cooking' ? self::POS_PENDING : null])->rowCount() === 1;
    }

    /** Updating one mode leaves the other mode and the original log row intact. */
    public function changeDate(int $holdId, string $date, int $revision): void
    {
        $this->ensureSchema();
        $hold = $this->read('dish_id', 'WHERE id=?', [$holdId])[0] ?? null;
        if ($hold === null) throw new \InvalidArgumentException('Стоп уже закончился. Обновите страницу.');
        $changed = $this->withDishLock((int)$hold['dish_id'], 5, function () use ($holdId, $date, $revision): bool {
            $now = $this->now();
            $hold = $this->read('until_ts, revision, mode, pos_state', 'WHERE id=? AND until_ts>?', [$holdId, $now])[0] ?? null;
            if ($hold === null) throw new \InvalidArgumentException('Стоп уже закончился. Обновите страницу.');
            $until = self::dateDeadline($date, $now);
            if ((int)$hold['until_ts'] === $until) return false;
            if ((int)$hold['revision'] !== $revision) throw new \InvalidArgumentException('Срок уже изменился. Обновите страницу.');
            $state = $hold['mode'] === 'not_cooking' ? (int)$hold['pos_state'] : null;
            $this->db->query("UPDATE {$this->table()} SET until_ts=?, revision=?, pos_state=? WHERE id=?",
                [$until, $revision + 1, $state, $holdId]);
            return true;
        });
        if ($changed) $this->changed();
    }

    private function withDishLock(int $dishId, int $seconds, callable $work): mixed
    {
        $name = 'dish_stop_' . sha1($this->table() . ':' . $dishId);
        if ((int)$this->db->query('SELECT GET_LOCK(?, ?)', [$name, $seconds])->fetchColumn() !== 1) {
            if ($seconds === 0) return null;
            throw new \InvalidArgumentException('Стоп обновляется. Попробуйте ещё раз.');
        }
        try {
            return $work();
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    private function hasKitchenStop(int $dishId, int $now): bool
    {
        return $this->read('id', "WHERE dish_id=? AND mode='not_cooking' AND until_ts>? LIMIT 1", [$dishId, $now]) !== [];
    }

    /** «Снять стоп»: ends an active stop now; a not_cooking dish is shown on the register right away. */
    public function end(int $holdId, string $actor): void
    {
        $this->ensureSchema();
        $hold = $this->read('dish_id, mode', 'WHERE id=?', [$holdId])[0] ?? null;
        if ($hold === null) throw new \InvalidArgumentException('Стоп уже закончился. Обновите страницу.');
        $dishId = (int)$hold['dish_id'];
        $this->withDishLock($dishId, 5, function () use ($holdId, $actor, $hold, $dishId): void {
            $now = $this->now();
            $updated = $this->db->query("UPDATE {$this->table()} SET until_ts=?, ended_by=? WHERE id=? AND until_ts>?", [$now, $actor, $holdId, $now]);
            if ($updated->rowCount() === 0) throw new \InvalidArgumentException('Стоп уже закончился. Обновите страницу.');
            if ($hold['mode'] === 'not_cooking' && $this->pos !== null) $this->restore($holdId, $dishId, $now);
        });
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
        $this->ensureSchema();
        $now = $this->now();
        $where = "WHERE mode='not_cooking' AND restored_ts IS NULL AND until_ts<=?";
        // Legacy rows the old service already abandoned need an operator, not a new show.
        $due = array_merge(
            $this->read('id, dish_id', $where . ' AND pos_state IS NOT NULL ORDER BY id', [$now]),
            $this->read('id, dish_id', $where . ' AND pos_state IS NULL AND until_ts>? ORDER BY id', [$now, $now - 172800]),
        );
        foreach ($due as $row) {
            $id = (int)$row['id'];
            $dishId = (int)$row['dish_id'];
            $result = $this->withDishLock($dishId, 0, fn() => $this->restore($id, $dishId, $this->now()));
            if ($result !== null) $out[$result]++;
        }
        $recovered = false;
        foreach ($this->read('id, dish_id', "WHERE mode='not_cooking' AND pos_state=? AND until_ts>?", [self::POS_PENDING, $now]) as $row) {
            $id = (int)$row['id'];
            $dishId = (int)$row['dish_id'];
            try {
                if ($this->withDishLock($dishId, 0, fn() => $this->finishPendingHide($id, $dishId))) $recovered = true;
            } catch (\RuntimeException) {
                $out['failed']++;
            }
        }
        if ($out['restored'] || $recovered) $this->changed();
        return $out;
    }

    private function finishPendingHide(int $id, int $dishId): bool
    {
        if (!$this->read('id', 'WHERE id=? AND pos_state=? AND until_ts>?', [$id, self::POS_PENDING, $this->now()])) return false;
        try {
            $state = $this->pos->state($dishId);
            if (!$state['dish']) throw new \RuntimeException('Poster больше не считает позицию тех. картой.');
            if ($state['visible']) {
                $this->pos->setVisible($dishId, false);
                $this->db->query("UPDATE {$this->table()} SET pos_state=?, restore_error=NULL WHERE id=?", [self::POS_CONFIRMED, $id]);
            } else {
                // A readback of an already hidden dish cannot certify that our write hid it.
                $this->db->query("UPDATE {$this->table()} SET pos_state=? WHERE id=?", [self::POS_UNVERIFIED, $id]);
            }
        } catch (\Throwable $e) {
            $this->db->query("UPDATE {$this->table()} SET restore_error=? WHERE id=?", [mb_substr($e->getMessage(), 0, 250), $id]);
            throw new \RuntimeException('Poster не скрыл блюдо: ' . $e->getMessage(), 0, $e);
        }
        return true;
    }

    private function restore(int $id, int $dishId, int $now): ?string
    {
        $hold = $this->read('pos_state, ended_by', 'WHERE id=? AND restored_ts IS NULL AND until_ts<=?', [$id, $now])[0] ?? null;
        if ($hold === null) return null;
        $restoreError = null;
        if (!$this->hasKitchenStop($dishId, $now)) {
            try {
                $state = $this->pos->state($dishId);
                if ($state['dish'] && !$state['visible'] && empty($state['globally_hidden'])) {
                    if ((int)$hold['pos_state'] !== self::POS_CONFIRMED || $hold['ended_by'] === self::POS_ERROR_ACTOR) {
                        $restoreError = 'Источник скрытия в кассе не подтверждён. Проверьте блюдо в Poster.';
                    } else {
                        $this->pos->setVisible($dishId, true);
                    }
                }
            } catch (\Throwable $e) {
                $this->db->query("UPDATE {$this->table()} SET restore_error=? WHERE id=?", [mb_substr($e->getMessage(), 0, 250), $id]);
                return 'failed';
            }
        }
        $this->db->query("UPDATE {$this->table()} SET restored_ts=?, restore_error=? WHERE id=? AND restored_ts IS NULL", [$now, $restoreError, $id]);
        return 'restored';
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
                ADD COLUMN IF NOT EXISTS restore_error VARCHAR(255) NULL,
                ADD COLUMN IF NOT EXISTS pos_state TINYINT NULL,
                ADD COLUMN IF NOT EXISTS revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
                ADD INDEX IF NOT EXISTS kitchen_restore(mode, restored_ts, until_ts)");
        });
    }
}
