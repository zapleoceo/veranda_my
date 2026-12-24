<?php

declare(strict_types=1);

namespace App\Mcp\Repositories;

use App\Infrastructure\Database;
use App\Mcp\Contracts\OAuthRepositoryInterface;

final class OAuthRepository implements OAuthRepositoryInterface
{
    public function __construct(private readonly Database $db) {}

    public function issueCode(string $clientId, string $redirectUri, string $challenge, string $email): ?string
    {
        $code = bin2hex(random_bytes(32));
        $t = $this->table();
        $this->db->query("DELETE FROM {$t} WHERE expires_at < NOW()");
        $created = $this->db->query(
            "INSERT INTO {$t} (code_hash, client_hash, redirect_uri, code_challenge, user_id, user_email, expires_at)
             SELECT ?, ?, ?, ?, u.id, u.email, NOW() + INTERVAL 1 MINUTE
             FROM {$this->db->t('users')} u WHERE u.email = ? AND u.is_active = 1",
            [hash('sha256', $code), hash('sha256', $clientId), $redirectUri, $challenge, $email]
        )->rowCount() === 1;
        return $created ? $code : null;
    }

    public function consumeCode(string $code): ?array
    {
        $t    = $this->table();
        $hash = hash('sha256', $code);
        $row  = $this->db->query(
            "SELECT client_hash, redirect_uri, code_challenge, user_id, user_email FROM {$t} WHERE code_hash = ? AND expires_at >= NOW() LIMIT 1",
            [$hash]
        )->fetch();
        if (!is_array($row)) return null;
        // Из двух одновременных запросов строку удалит только один.
        if ($this->db->query("DELETE FROM {$t} WHERE code_hash = ?", [$hash])->rowCount() !== 1) return null;
        return ['user_id' => (int) $row['user_id']] + $row;
    }

    private function table(): string
    {
        Schema::ensure($this->db);
        return $this->db->t('mcp_oauth_codes');
    }
}
