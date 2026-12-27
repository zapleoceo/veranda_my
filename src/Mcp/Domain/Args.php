<?php

declare(strict_types=1);

namespace App\Mcp\Domain;

use App\Payday3\Domain\DateRange;

/**
 * Аргументы вызова. Неверное значение — понятная ошибка, а не тихая подмена:
 * иначе модель получит данные за другой день и не узнает об этом.
 */
final class Args
{
    /** @param array<string,mixed> $values */
    public function __construct(private readonly array $values) {}

    /** Схема периода для описания инструмента. */
    public const RANGE = [
        'date_from' => ['type' => 'string', 'description' => 'Первый день, ГГГГ-ММ-ДД. По умолчанию сегодня (время Вьетнама).'],
        'date_to'   => ['type' => 'string', 'description' => 'Последний день включительно, ГГГГ-ММ-ДД. По умолчанию равен date_from.'],
    ];

    public function date(string $key, ?string $default = null): string
    {
        $v = $this->values[$key] ?? null;
        if ($v === null || $v === '') return $default ?? date('Y-m-d');
        if (!is_string($v) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $v, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new ToolError("{$key}: нужна дата в виде ГГГГ-ММ-ДД.");
        }
        return $v;
    }

    /** Период не длиннее месяца — тот же предел, что у страниц сайта. */
    public function range(): DateRange
    {
        $from = $this->date('date_from', $this->has('date_to') ? $this->date('date_to') : null);
        $to   = $this->date('date_to', $from);
        return DateRange::of($from, $to)->limitedTo(DateRange::MAX_READ_DAYS);
    }

    /** @return array{0:int,1:int} год и месяц */
    public function month(string $key): array
    {
        $v = $this->values[$key] ?? null;
        if ($v === null || $v === '') return [(int) date('Y'), (int) date('n')];
        if (!is_string($v) || !preg_match('/\A(20[2-9]\d)-(0[1-9]|1[0-2])\z/', $v, $m)) {
            throw new ToolError("{$key}: нужен месяц в виде ГГГГ-ММ.");
        }
        return [(int) $m[1], (int) $m[2]];
    }

    public function int(string $key, ?int $default = null): int
    {
        $v = $this->values[$key] ?? null;
        if ($v === null || $v === '') {
            return $default ?? throw new ToolError("{$key}: обязательный параметр.");
        }
        $n = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (is_bool($v) || $n === false) throw new ToolError("{$key}: нужно целое число больше нуля.");
        return $n;
    }

    public function nonNegativeInt(string $key): int
    {
        $v = $this->values[$key] ?? null;
        $n = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($v === null || $v === '' || is_bool($v) || $n === false) {
            throw new ToolError("{$key}: required non-negative integer.");
        }
        return $n;
    }

    public function string(string $key, string $default = ''): string
    {
        $v = $this->values[$key] ?? $default;
        if (!is_string($v)) throw new ToolError("{$key}: нужна строка.");
        return trim($v);
    }

    /** @param list<string> $allowed */
    public function oneOf(string $key, array $allowed, string $default): string
    {
        $v = $this->string($key, $default);
        if (!in_array($v, $allowed, true)) throw new ToolError("{$key}: допустимо " . implode(', ', $allowed) . '.');
        return $v;
    }

    public function list(string $key): array
    {
        $v = $this->values[$key] ?? null;
        if (!is_array($v) || !array_is_list($v) || !$v) throw new ToolError("{$key}: требуется непустой список.");
        return $v;
    }

    public function provided(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    private function has(string $key): bool
    {
        return !in_array($this->values[$key] ?? null, [null, ''], true);
    }
}
