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
        return self::decode($row['result_json'], $requestId);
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
