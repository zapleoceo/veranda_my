<?php

declare(strict_types=1);

namespace App\Mcp\Domain;

/**
 * Один инструмент MCP. Право объявлено рядом с описанием, поэтому инструмент
 * без права создать нельзя, а список и вызов проверяют одно и то же.
 */
final class Tool
{
    /**
     * @param list<string>                      $permissions достаточно любого из этих прав
     * @param array<string,array<string,mixed>> $properties  JSON Schema аргументов
     * @param \Closure(Args, Caller): mixed     $handler
     * @param list<string>                      $required
     * @param list<string>                      $requiredPermissions нужны все эти права, дополнительно к permissions
     */
    public function __construct(
        public readonly string   $name,
        public readonly string   $title,
        public readonly string   $description,
        public readonly array    $permissions,
        public readonly array    $properties,
        public readonly \Closure $handler,
        public readonly array    $required = [],
        public readonly bool     $readOnly = true,
        public readonly array    $requiredPermissions = [],
    ) {
        if ($permissions === []) {
            throw new \LogicException("Инструмент {$name}: не указано право");
        }
    }

    public function allowedFor(Caller $caller): bool
    {
        foreach ($this->requiredPermissions as $key) {
            if (!$caller->canAny($key)) return false;
        }
        return ($this->readOnly || $caller->writeEnabled) && $caller->canAny(...$this->permissions);
    }

    /** @return array<string,mixed> запись для tools/list */
    public function describe(): array
    {
        $schema = ['type' => 'object', 'properties' => $this->properties === [] ? new \stdClass() : $this->properties];
        if ($this->required !== []) $schema['required'] = $this->required;

        return [
            'name'        => $this->name,
            'title'       => $this->title,
            'description' => $this->description,
            'inputSchema' => $schema,
            'annotations' => ['title' => $this->title, 'readOnlyHint' => $this->readOnly],
        ];
    }
}
