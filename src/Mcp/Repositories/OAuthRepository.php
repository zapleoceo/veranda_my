<?php

declare(strict_types=1);

namespace App\Mcp\Repositories;

use App\Infrastructure\Database;
use App\Mcp\Contracts\OAuthRepositoryInterface;

final class OAuthRepository implements OAuthRepositoryInterface
{
    public function __construct(private readonly Database $db) {}

    public function registerClient(string $name, array $redirectUris): string
    {
        $id = bin2hex(random_bytes(16));
        $this->db->query(
            "INSERT INTO {$this->table('clients')} (client_id, name, redirect_uris_json) VALUES (?, ?, ?)",
            [$id, $name, json_encode($redirectUris, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]
        );
        return $id;
    }

    public function findClient(string $clientId): ?array
    {
        $row = $this->db->query("SELECT * FROM {$this->table('clients')} WHERE client_id = ? LIMIT 1", [$clientId])->fetch();
        return is_array($row) ? [
            'client_id'     => (string) $row['client_id'],
            'name'          => (string) $row['name'],
            'redirect_uris' => (array) json_decode((string) $row['redirect_uris_json'], true),
        ] : null;
    }

    public function issueCode(string $clientId, string $redirectUri, string $challenge, string $email): string
    {
        $code = bin2hex(random_bytes(32));
        $t = $this->table('codes');
        $this->db->query("DELETE FROM {$t} WHERE expires_at < NOW()");
        $this->db->query(
            "INSERT INTO {$t} (code_hash, client_id, redirect_uri, code_challenge, user_email, expires_at)
             VALUES (?, ?, ?, ?, ?, NOW() + INTERVAL 10 MINUTE)",
            [hash('sha256', $code), $clientId, $redirectUri, $challenge, $email]
        );
        return $code;
    }

    public function consumeCode(string $code): ?array
    {
        $t    = $this->table('codes');
        $hash = hash('sha256', $code);
        $row  = $this->db->query(
            "SELECT client_id, redirect_uri, code_challenge, user_email FROM {$t} WHERE code_hash = ? AND expires_at >= NOW() LIMIT 1",
            [$hash]
        )->fetch();
        if (!is_array($row)) return null;
        // Из двух одновременных запросов строку удалит только один.
        return $this->db->query("DELETE FROM {$t} WHERE code_hash = ?", [$hash])->rowCount() === 1 ? $row : null;
    }

    private function table(string $name): string
    {
        Schema::ensure($this->db);
        return $this->db->t('mcp_oauth_' . $name);
    }
}
