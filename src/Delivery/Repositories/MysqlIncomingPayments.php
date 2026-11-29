<?php

declare(strict_types=1);

namespace App\Delivery\Repositories;

use App\Delivery\Contracts\IncomingPaymentsInterface;
use App\Infrastructure\Database;

/**
 * Incoming transfers from sepay_transactions (filled by the SePay sync and,
 * when enabled, the SePay webhook).
 */
final class MysqlIncomingPayments implements IncomingPaymentsInterface
{
    public function __construct(private readonly Database $db) {}

    public function since(\DateTimeImmutable $since): array
    {
        $rows = $this->db->query(
            "SELECT sepay_id, transfer_amount, content, description, transaction_date
               FROM {$this->db->t('sepay_transactions')}
              WHERE transfer_type = 'in' AND transaction_date >= ? AND COALESCE(was_deleted, 0) = 0
              ORDER BY transaction_date, sepay_id",
            [$since->format('Y-m-d H:i:s')]
        )->fetchAll();

        return array_map(static fn(array $r) => [
            'sepay_id'   => (int)$r['sepay_id'],
            'amount_vnd' => (int)$r['transfer_amount'],
            'text'       => trim((string)$r['content'] . ' ' . (string)$r['description']),
            'at'         => (string)$r['transaction_date'],
        ], $rows);
    }
}
