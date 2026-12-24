<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Payday3\Contracts\SessionStoreInterface;

/** У запроса MCP нет сессии: кэш справочников живёт до конца запроса. */
final class MemoryStore implements SessionStoreInterface
{
    /** @var array<string,mixed> */
    private array $values = [];

    public function get(string $key): mixed { return $this->values[$key] ?? null; }
    public function set(string $key, mixed $value): void { $this->values[$key] = $value; }
    public function remove(string $key): void { unset($this->values[$key]); }
}
