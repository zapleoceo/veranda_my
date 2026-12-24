<?php

declare(strict_types=1);

namespace App\Mcp\Services;

use App\Mcp\Contracts\ToolsetInterface;
use App\Mcp\Domain\Caller;
use App\Mcp\Domain\Tool;

/** Каталог инструментов, отфильтрованный по правам. */
final class ToolRegistry
{
    /** @var array<string,Tool> */
    private array $tools = [];

    /** @param iterable<ToolsetInterface> $toolsets */
    public function __construct(iterable $toolsets)
    {
        foreach ($toolsets as $set) {
            foreach ($set->tools() as $tool) {
                if (isset($this->tools[$tool->name])) throw new \LogicException("Инструмент {$tool->name} объявлен дважды");
                $this->tools[$tool->name] = $tool;
            }
        }
    }

    /** @return list<Tool> */
    public function availableTo(Caller $caller): array
    {
        return array_values(array_filter($this->tools, static fn (Tool $t): bool => $t->allowedFor($caller)));
    }

    /** Null — инструмента нет или на него нет права: различия наружу не видно. */
    public function find(string $name, Caller $caller): ?Tool
    {
        $tool = $this->tools[$name] ?? null;
        return $tool !== null && $tool->allowedFor($caller) ? $tool : null;
    }
}
