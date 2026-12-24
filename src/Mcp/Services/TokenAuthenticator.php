<?php

declare(strict_types=1);

namespace App\Mcp\Services;

use App\Mcp\Contracts\TokenRepositoryInterface;
use App\Mcp\Domain\Caller;
use App\Services\UserPermissionsService;

/**
 * Токен → сотрудник с его текущими правами. Права читаются на каждый запрос тем
 * же кодом, что и на сайте: снятая галочка или отключение действуют сразу.
 */
final class TokenAuthenticator
{
    public function __construct(
        private readonly TokenRepositoryInterface $tokens,
        private readonly UserPermissionsService   $permissions,
    ) {}

    /** @throws \Throwable база недоступна */
    public function authenticate(string $authorization): ?Caller
    {
        if (!preg_match('/\ABearer\s+(\S+)\s*\z/i', $authorization, $m)) return null;
        $row = $this->tokens->find($m[1]);
        if ($row === null) return null;
        $permissions = $this->permissions->resolve($row['user_email']);
        if ($permissions === null) return null;
        $this->tokens->touch($row['id']);
        return new Caller($row['user_email'], $row['id'], $permissions);
    }
}
