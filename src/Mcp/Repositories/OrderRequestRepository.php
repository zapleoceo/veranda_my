<?php

declare(strict_types=1);

namespace App\Mcp\Repositories;

use App\Infrastructure\Database;
use App\Mcp\Domain\ToolError;

/** Durable write-ahead receipt. No expiration: an ambiguous old request must
 * never silently become a new order. */
final class OrderRequestRepository
{
    public function __construct(private readonly Database $db) {}

    /** null = this caller reserved the key; otherwise return prior result. */
    public function claim(int $userId, string $requestId, string $fingerprint): ?array
    {
        $table = $this->table();
        try {
            $this->db->query("INSERT INTO {$table} (user_id, request_id, fingerprint) VALUES (?, ?, ?)",
                [$userId, $requestId, $fingerprint]);
            return null;
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) throw $e;
        }
        $row = $this->find($userId, $requestId);
        if ($row === null || !hash_equals($row['fingerprint'], $fingerprint)) {
            throw new ToolError('Этот request_id уже использован для другого заказа.');
        }
        $result = self::decode($row['result_json'], $requestId);
        // Only a receipt explicitly recorded before any external write is retryable.
        // The CAS ensures that simultaneous retries cannot both reserve the same key.
        if (($result['state'] ?? '') === 'not_sent' && $row['result_json'] !== null) {
            $reserved = $this->db->query("UPDATE {$table} SET result_json = NULL
                WHERE user_id = ? AND request_id = ? AND fingerprint = ? AND result_json = ?",
                [$userId, $requestId, $fingerprint, $row['result_json']])->rowCount();
            if ($reserved === 1) return null;
            return $this->status($userId, $requestId);
        }
        return $result;
    }

    /** Persistent correlation, stored before the first Poster create.
     * A second bind or a missing receipt fails closed. */
    public function bindOrder(int $userId, string $requestId, int $orderId): void
    {
        if ($orderId <= 0) throw new ToolError('Неверный номер заказа.');
        $writes = $this->db->query(
            "INSERT INTO {$this->db->t('mcp_order_reservations')} (user_id, request_id, guest_order_id)
             SELECT user_id, request_id, ? FROM {$this->table()}
             WHERE user_id = ? AND request_id = ? AND result_json IS NULL",
            [$orderId, $userId, $requestId]
        )->rowCount();
        if ($writes !== 1) throw new ToolError('Не удалось связать номер заказа с запросом.');
    }

    public function orderId(int $userId, string $requestId): ?int
    {
        Schema::ensure($this->db);
        $row = $this->db->query(
            "SELECT guest_order_id FROM {$this->db->t('mcp_order_reservations')} WHERE user_id = ? AND request_id = ?",
            [$userId, $requestId]
        )->fetch();
        return is_array($row) ? (int) $row['guest_order_id'] : null;
    }

    public function finish(int $userId, string $requestId, array $result): void
    {
        $this->db->query(
            "UPDATE {$this->table()} SET result_json = ? WHERE user_id = ? AND request_id = ? AND result_json IS NULL",
            [json_encode($result, JSON_THROW_ON_ERROR), $userId, $requestId]
        );
    }

    public function status(int $userId, string $requestId): array
    {
        $row = $this->find($userId, $requestId);
        return $row === null ? ['request_id' => $requestId, 'state' => 'not_found'] : self::decode($row['result_json'], $requestId);
    }

    private function find(int $userId, string $requestId): ?array
    {
        $row = $this->db->query(
            "SELECT fingerprint, result_json FROM {$this->table()} WHERE user_id = ? AND request_id = ?",
            [$userId, $requestId]
        )->fetch();
        return is_array($row) ? $row : null;
    }

    private static function decode(?string $json, string $id): array
    {
        if ($json === null) return ['request_id' => $id, 'state' => 'check_required'];
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function table(): string
    {
        Schema::ensure($this->db);
        return $this->db->t('mcp_order_requests');
    }
}
