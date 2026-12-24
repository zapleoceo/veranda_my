<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Mcp\Domain\ToolError;
use App\Schedule\Services\ScheduleStateService;

/** График смен. */
final class ScheduleTools extends AbstractToolset
{
    public function tools(): array
    {
        $p = ['schedule'];
        return [
            new Tool('schedule_current', 'График смен',
                'Текущий график: blocks — зоны и слоты, shifts — смены по датам и зонам. Имена сотрудников по id — в schedule_staff.',
                $p, Args::RANGE,
                function (Args $a): array {
                    $loaded = $this->get(ScheduleStateService::class)->loadCurrent();
                    return ['version' => $loaded['version']] + self::view($loaded['state'], $a);
                }),

            new Tool('schedule_staff', 'График: сотрудники и залы',
                'Сотрудники для графика (имя, роль, метка), залы и дополнительные зоны.',
                $p, [],
                function (): array {
                    $s = $this->get(ScheduleStateService::class);
                    return ['employees' => array_map(self::staff(...), $s->fetchEmployees()), 'halls' => $s->fetchHalls(), 'zones' => $s->listZones()];
                }),

            new Tool('schedule_versions', 'График: сохранённые версии',
                'Список сохранённых версий графика. С version_id — смены одной версии за период.',
                $p, Args::RANGE + ['version_id' => ['type' => 'integer', 'description' => 'id версии из списка.']],
                function (Args $a): array {
                    $s  = $this->get(ScheduleStateService::class);
                    $id = $a->int('version_id', 0);
                    if ($id === 0) return ['versions' => $s->listSnapshots()];
                    return self::view($s->loadSnapshot($id) ?? throw new ToolError('Такой версии графика нет.'), $a);
                }),
        ];
    }

    /** Без ставки: зарплатные данные в Claude не отдаём, пока это не решил владелец. */
    private static function staff(array $e): array
    {
        return array_intersect_key($e, array_flip(['id', 'name', 'poster_role', 'tag', 'in_schedule', 'can_be_senior']));
    }

    /** @param array<string,mixed> $state */
    private static function view(array $state, Args $a): array
    {
        $range = $a->range();
        return [
            'range'  => $range->asArray(),
            'blocks' => $state['blocks'] ?? [],
            'shifts' => (object) array_filter((array) ($state['shifts'] ?? []),
                static fn ($day): bool => $day >= $range->from && $day <= $range->to, ARRAY_FILTER_USE_KEY),
        ];
    }
}
