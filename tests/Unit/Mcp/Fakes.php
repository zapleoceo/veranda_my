<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Contracts\CallLogInterface;
use App\Mcp\Contracts\OAuthRepositoryInterface;
use App\Mcp\Contracts\TokenRepositoryInterface;
use App\Mcp\Domain\Caller;

final class FakeTokens implements TokenRepositoryInterface
{
    /** @var array<string,array{id:int,user_email:string,name:string}> */
    public array $rows = [];
    public array $touched = [];

    /** Кого «база» считает действующим: email → users.id; остальные получают id 1. */
    public array $users = [];

    public function issue(string $email, string $name, ?int $userId = null): ?string
    {
        if ($userId !== null && ($this->users[$email] ?? 1) !== $userId) return null;
        $token = 'vrnd_mcp_' . (count($this->rows) + 1);
        $this->rows[$token] = ['id' => count($this->rows) + 1, 'user_email' => $email, 'name' => $name];
        return $token;
    }
    /** Права по email; null — сотрудника нет или он отключён. */
    public ?\Closure $permissionsOf = null;

    public function find(string $token): ?array
    {
        if (!isset($this->rows[$token])) return null;
        $json = $this->permissionsOf !== null ? ($this->permissionsOf)($this->rows[$token]['user_email']) : '{}';
        return $json === null ? null : $this->rows[$token] + ['permissions_json' => $json];
    }
    public function touch(int $id): void { $this->touched[] = $id; }
    public function listActive(?string $email = null): array
    {
        $rows = array_filter($this->rows, static fn ($r) => $email === null || $r['user_email'] === $email);
        return array_map(static fn ($r) => $r + ['created_at' => '2026-12-24 10:00:00', 'last_used_at' => null], array_values($rows));
    }
    public function revoke(int $id, string $by, ?string $email = null): bool
    {
        foreach ($this->rows as $token => $r) {
            if ($r['id'] === $id && ($email === null || $r['user_email'] === $email)) { unset($this->rows[$token]); return true; }
        }
        return false;
    }
    public function revokeAll(string $email, string $by): void {}
    public function setWrite(int $id, string $email, bool $enabled): bool
    {
        foreach ($this->rows as $token => $row) {
            if ($row['id'] === $id && $row['user_email'] === $email) {
                $this->rows[$token]['write_enabled'] = $enabled;
                return true;
            }
        }
        return false;
    }
}

final class FakeOAuth implements OAuthRepositoryInterface
{
    private array $codes = [];

    public function issueCode(string $clientId, string $redirectUri, string $challenge, string $email): ?string
    {
        $code = 'code' . (count($this->codes) + 1);
        $this->codes[$code] = [
            'client_hash' => hash('sha256', $clientId), 'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge, 'user_id' => 1, 'user_email' => $email,
        ];
        return $code;
    }
    public function consumeCode(string $code): ?array
    {
        $row = $this->codes[$code] ?? null;
        unset($this->codes[$code]);
        return $row;
    }
}

final class FakeLog implements CallLogInterface
{
    public array $rows = [];
    public bool $down = false;
    public function record(Caller $caller, string $tool, array $arguments, bool $ok, int $durationMs): void
    {
        if ($this->down) throw new \PDOException('log down');
        $this->rows[] = [$caller->email, $caller->tokenId, $tool, $arguments, $ok];
    }
}
