<?php

declare(strict_types=1);

namespace App\Mcp\Repositories;

use App\Infrastructure\Database;
use App\Mcp\Contracts\TokenRepositoryInterface;

final class TokenRepository implements TokenRepositoryInterface
{
    /** По префиксу утёкший токен узнают сканеры секретов и люди. */
    private const PREFIX = 'vrnd_mcp_';

    public function __construct(private readonly Database $db) {}

    public function issue(string $email, string $name, ?int $userId = null): ?string
    {
        $token = self::PREFIX . bin2hex(random_bytes(32));
        $created = $this->db->query(
            "INSERT INTO {$this->table()} (token_hash, user_id, user_email, name)
             SELECT ?, u.id, u.email, ? FROM {$this->db->t('users')} u WHERE u.email = ? AND u.is_active = 1"
                . ($userId !== null ? ' AND u.id = ?' : ''),
            array_merge([self::hash($token), mb_substr($name, 0, 100), $email], $userId !== null ? [$userId] : [])
        )->rowCount() === 1;
        return $created ? $token : null;
    }

    public function find(string $token): ?array
    {
        if (!str_starts_with($token, self::PREFIX)) return null;
        $row = $this->db->query(
            // Токен принадлежит записи users.id: после удаления и повторного
            // добавления того же email старый токен к новой записи не подходит.
            "SELECT t.id, t.user_email, u.permissions_json FROM {$this->table()} t
             JOIN {$this->db->t('users')} u ON u.id = t.user_id AND u.email = t.user_email AND u.is_active = 1
             WHERE t.token_hash = ? AND t.revoked_at IS NULL LIMIT 1",
            [self::hash($token)]
        )->fetch();
        return is_array($row) ? ['id' => (int) $row['id']] + $row : null;
    }

    public function touch(int $id): void
    {
        $this->db->query(
            "UPDATE {$this->table()} SET last_used_at = NOW()
             WHERE id = ? AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL 1 MINUTE)",
            [$id]
        );
    }

    public function listActive(?string $email = null): array
    {
        return $this->db->query(
            "SELECT id, user_email, name, created_at, last_used_at FROM {$this->table()}
             WHERE revoked_at IS NULL" . ($email !== null ? ' AND user_email = ?' : '') . ' ORDER BY id DESC',
            $email !== null ? [$email] : []
        )->fetchAll();
    }

    public function revoke(int $id, string $by, ?string $email = null): bool
    {
        return $this->db->query(
            "UPDATE {$this->table()} SET revoked_at = NOW(), revoked_by = ?
             WHERE id = ? AND revoked_at IS NULL" . ($email !== null ? ' AND user_email = ?' : ''),
            $email !== null ? [$by, $id, $email] : [$by, $id]
        )->rowCount() === 1;
    }

    public function revokeAll(string $email, string $by): void
    {
        $this->db->query(
            "UPDATE {$this->table()} SET revoked_at = NOW(), revoked_by = ? WHERE user_email = ? AND revoked_at IS NULL",
            [$by, $email]
        );
    }

    /** Токен случайный, 256 бит: быстрый хеш безопасен, подобрать нечего. */
    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private function table(): string
    {
        Schema::ensure($this->db);
        return $this->db->t('mcp_tokens');
    }
}
