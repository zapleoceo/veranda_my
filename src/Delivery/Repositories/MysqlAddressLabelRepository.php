<?php

declare(strict_types=1);

namespace App\Delivery\Repositories;

use App\Delivery\Contracts\AddressLabelRepositoryInterface;
use App\Infrastructure\Database;

/** Table tma_address_labels: (Poster client id, point) → the guest's label. */
final class MysqlAddressLabelRepository implements AddressLabelRepositoryInterface
{
    private static bool $schemaReady = false;

    public function __construct(private readonly Database $db)
    {
        $this->ensureSchema();
    }

    public static function key(float $lat, float $lng): string
    {
        return number_format(round($lat, 5), 5, '.', '') . ',' . number_format(round($lng, 5), 5, '.', '');
    }

    public function labelsFor(int $clientId): array
    {
        $out = [];
        foreach ($this->db->query(
            "SELECT point_key, label FROM {$this->db->t('tma_address_labels')} WHERE client_id = ?", [$clientId]
        )->fetchAll() as $r) {
            $out[(string)$r['point_key']] = (string)$r['label'];
        }
        return $out;
    }

    public function save(int $clientId, float $lat, float $lng, string $label): void
    {
        $this->db->query(
            "INSERT INTO {$this->db->t('tma_address_labels')} (client_id, point_key, label, updated_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE label = VALUES(label), updated_at = VALUES(updated_at)",
            [$clientId, self::key($lat, $lng), mb_substr($label, 0, 30), date('Y-m-d H:i:s')]
        );
    }

    private function ensureSchema(): void
    {
        if (self::$schemaReady) return;
        SchemaOnce::ensure($this->db->t('tma_address_labels'), __FILE__, fn() => $this->createSchema());
        self::$schemaReady = true;
    }

    private function createSchema(): void
    {
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS {$this->db->t('tma_address_labels')} (
                client_id  INT UNSIGNED NOT NULL,
                point_key  VARCHAR(24) NOT NULL,
                label      VARCHAR(30) NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (client_id, point_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }
}
