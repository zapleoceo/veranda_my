<?php
declare(strict_types=1);

namespace App\Delivery\Services;

use App\Infrastructure\Database;
use PDOException;

/** Append-only courier holds. Poster itself is never written here. */
final class DishStopService
{
    public const DURATIONS = [15,30,60,120,240,480,1440];
    public function __construct(private readonly Database $db) {}

    public static function allowed(array $row): bool
    {
        if (trim((string)($row['telegram_username'] ?? '')) === '') return false;
        $p = json_decode((string)($row['permissions_json'] ?? ''), true);
        return is_array($p) && (!empty($p['admin']) || !empty($p['telegram_ack']) || !empty($p['exclude_toggle']));
    }

    public function canTelegram(string $username): bool
    {
        $username = strtolower(ltrim(trim($username), '@'));
        if ($username === '') return false;
        $t = $this->db->t('users');
        $row = $this->db->query("SELECT telegram_username,permissions_json FROM {$t} WHERE telegram_username=? LIMIT 1", [$username])->fetch();
        return is_array($row) && self::allowed($row);
    }

    public function canBrowser(string $email): bool
    {
        if (trim($email) === '') return false;
        $t = $this->db->t('users');
        $row = $this->db->query("SELECT telegram_username,permissions_json FROM {$t} WHERE email=? LIMIT 1", [$email])->fetch();
        return is_array($row) && self::allowed($row);
    }

    public static function validate(string $mode, int $duration, string $reason): string
    {
        if ($mode !== 'courier') throw new \InvalidArgumentException('Режим «Не готовим» пока недоступен: стоп в кассе Poster не подтверждён.');
        if (!in_array($duration, self::DURATIONS, true)) throw new \InvalidArgumentException('Выберите срок возобновления.');
        $reason = trim($reason);
        if (!preg_match('/\A(?=.{1,500}\z).*\S/su', $reason)) throw new \InvalidArgumentException('Введите причину от 1 до 500 символов.');
        return $reason;
    }

    /** An absent table on first install means no stops. Other DB errors must not silently bypass a hold. */
    private function read(string $fields, string $tail, array $params): array
    {
        $t = $this->db->t('delivery_courier_holds');
        try { return $this->db->query("SELECT {$fields} FROM {$t} {$tail}", $params)->fetchAll(); }
        catch (PDOException $e) { if ($e->getCode() === '42S02') return []; throw $e; }
    }

    public function activeIds(): array
    {
        return array_map('intval', array_column($this->read('DISTINCT dish_id', 'WHERE until_ts>?', [time()]), 'dish_id'));
    }

    public function history(): array
    {
        return $this->read('dish_name, actor, reason, started_ts, until_ts', 'ORDER BY id DESC LIMIT 70', []);
    }

    public function add(int $id, string $name, string $actor, string $mode, int $minutes, string $reason, string $requestId): void
    {
        $reason = self::validate($mode, $minutes, $reason);
        if ($id < 1 || trim($name) === '' || !preg_match('/^[a-f0-9]{32}$/D', $requestId)) throw new \InvalidArgumentException('Обновите страницу и выберите блюдо.');
        $t = $this->db->t('delivery_courier_holds');
        $this->db->query("CREATE TABLE IF NOT EXISTS {$t} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, request_id CHAR(32) NOT NULL UNIQUE,
            dish_id BIGINT UNSIGNED NOT NULL, dish_name VARCHAR(255) NOT NULL, actor VARCHAR(254) NOT NULL,
            reason VARCHAR(500) NOT NULL, started_ts BIGINT NOT NULL, until_ts BIGINT NOT NULL,
            INDEX active_holds(until_ts,dish_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $now = time();
        // A retry retains the first actor, reason and expiry — no second audit event or extension.
        $this->db->query("INSERT INTO {$t} (request_id,dish_id,dish_name,actor,reason,started_ts,until_ts) VALUES (?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE request_id=request_id", [$requestId,$id,$name,$actor,$reason,$now,$now+$minutes*60]);
    }
}
