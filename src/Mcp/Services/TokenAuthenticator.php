<?php

declare(strict_types=1);

namespace App\Mcp\Services;

use App\Mcp\Contracts\TokenRepositoryInterface;
use App\Mcp\Domain\Caller;
use App\Services\UserPermissionsService;

/**
 * Токен → сотрудник с его текущими правами. Права читаются на каждый запрос и
 * считаются тем же кодом, что и на сайте: снятая галочка или отключение действуют сразу.
 */
final class TokenAuthenticator
{
    public function __construct(private readonly TokenRepositoryInterface $tokens) {}

    /** @throws \Throwable база недоступна */
    public function authenticate(string $authorization): ?Caller
    {
        if (!preg_match('/\ABearer\s+(\S+)\s*\z/i', $authorization, $m)) return null;
        $row = $this->tokens->find($m[1]);
        if ($row === null) return null;
        $this->tokens->touch($row['id']);
        return new Caller($row['user_email'], $row['id'], UserPermissionsService::effective($row['permissions_json']), (int) ($row['write_enabled'] ?? 0) === 1);
    }
}
