<?php

declare(strict_types=1);

namespace App\Delivery\Repositories;

use App\Delivery\Contracts\HiddenAddressRepositoryInterface;
use App\Infrastructure\Database;

/** Table tma_hidden_addresses: (Poster client id, Poster address id). */
final class MysqlHiddenAddressRepository implements HiddenAddressRepositoryInterface
{
    private static bool $schemaReady = false;

    public function __construct(private readonly Database $db)
    {
        $this->ensureSchema();
    }

    public function hiddenFor(int $clientId): array
    {
        $rows = $this->db->query(
            "SELECT address_id FROM {$this->db->t('tma_hidden_addresses')} WHERE client_id = ?",
            [$clientId]
        )->fetchAll();
        return array_map(static fn($r) => (int)$r['address_id'], $rows);
    }

    public function hide(int $clientId, int $addressId): void
    {
        $this->db->query(
            "INSERT IGNORE INTO {$this->db->t('tma_hidden_addresses')} (client_id, address_id, hidden_at) VALUES (?, ?, ?)",
            [$clientId, $addressId, date('Y-m-d H:i:s')]
        );
    }

    private function ensureSchema(): void
    {
        if (self::$schemaReady) return;
        SchemaOnce::ensure($this->db->t('tma_hidden_addresses'), __FILE__, fn() => $this->createSchema());
        self::$schemaReady = true;
    }

    private function createSchema(): void
    {
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS {$this->db->t('tma_hidden_addresses')} (
                client_id  INT UNSIGNED NOT NULL,
                address_id INT UNSIGNED NOT NULL,
                hidden_at  DATETIME NOT NULL,
                PRIMARY KEY (client_id, address_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }
}
