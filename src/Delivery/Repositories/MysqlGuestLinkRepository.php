<?php

declare(strict_types=1);

namespace App\Delivery\Repositories;

use App\Delivery\Contracts\GuestLinkRepositoryInterface;
use App\Infrastructure\Database;

/**
 * Table tma_links: Telegram user id → Poster client id. Two ids, no
 * personal data. Self-creates on first use, like the other modules.
 */
final class MysqlGuestLinkRepository implements GuestLinkRepositoryInterface
{
    private static bool $schemaReady = false;

    public function __construct(private readonly Database $db)
    {
        $this->ensureSchema();
    }

    public function clientIdFor(int $tgUserId): ?int
    {
        $row = $this->db->query(
            "SELECT client_id FROM {$this->db->t('tma_links')} WHERE tg_user_id = ?",
            [$tgUserId]
        )->fetch();
        return is_array($row) && (int)$row['client_id'] > 0 ? (int)$row['client_id'] : null;
    }

    public function link(int $tgUserId, int $clientId): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->query(
            "INSERT INTO {$this->db->t('tma_links')} (tg_user_id, client_id, linked_at, updated_at)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE client_id = VALUES(client_id), updated_at = VALUES(updated_at)",
            [$tgUserId, $clientId, $now, $now]
        );
    }

    public function unlink(int $tgUserId): void
    {
        $this->db->query("DELETE FROM {$this->db->t('tma_links')} WHERE tg_user_id = ?", [$tgUserId]);
    }

    private function ensureSchema(): void
    {
        if (self::$schemaReady) return;
        SchemaOnce::ensure($this->db->t('tma_links'), __FILE__, fn() => $this->createSchema());
        self::$schemaReady = true;
    }

    private function createSchema(): void
    {
        $this->db->getPdo()->exec(
            "CREATE TABLE IF NOT EXISTS {$this->db->t('tma_links')} (
                tg_user_id BIGINT NOT NULL PRIMARY KEY,
                client_id  INT NOT NULL,
                linked_at  DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                KEY idx_tma_links_client (client_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }
}
