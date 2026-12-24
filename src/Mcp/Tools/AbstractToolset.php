<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Contracts\ToolsetInterface;

/**
 * Сервисы берутся в момент вызова: список инструментов не должен создавать
 * подключения к Poster, почте и базе.
 */
abstract class AbstractToolset implements ToolsetInterface
{
    /** @param \Closure(string): object $services id сервиса → сервис */
    public function __construct(private readonly \Closure $services) {}

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    protected function get(string $id): object
    {
        return ($this->services)($id);
    }
}
