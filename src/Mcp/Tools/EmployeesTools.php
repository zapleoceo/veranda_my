<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Employees\PosterWorkedHours;
use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;

final class EmployeesTools extends AbstractToolset
{
    /** @return list<Tool> */
    public function tools(): array
    {
        return [
            new Tool('employees_worked_hours', 'Сотрудники: отработанные часы',
                'ID и отработанные часы сотрудников из списка раздела /employees за период до 31 дня включительно. При отсутствии отработанных минут возвращается 0, как на странице.',
                ['employees'], Args::RANGE,
                fn (Args $args): array => ['employees' => $this->get(PosterWorkedHours::class)->report($args->range())],
            ),
        ];
    }
}
