<?php

declare(strict_types=1);

namespace App\Mcp\Domain;

/** Кто пришёл с токеном: действующий сотрудник и его права на момент запроса. */
final class Caller
{
    /** @param array<string,bool> $permissions */
    public function __construct(
        public readonly string $email,
        public readonly int    $tokenId,
        private readonly array $permissions,
        public readonly bool   $writeEnabled = false,
    ) {}

    /** Достаточно любого из прав. */
    public function canAny(string ...$keys): bool
    {
        foreach ($keys as $key) {
            if (($this->permissions[$key] ?? false) === true) return true;
        }
        return false;
    }
}
