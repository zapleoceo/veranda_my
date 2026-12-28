<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Mcp\Domain\ToolError;

/** Загрузка по часам из раздела /zapara: только агрегаты. */
final class ZaparaTools extends AbstractToolset
{
    /** @return list<Tool> */
    public function tools(): array
    {
        return [
            new Tool('zapara_day', 'Запара: день по часам',
                'Закрытые чеки и блюда (всего, бар, кухня) по часам открытия чека с 9 до 23 за один день, время Вьетнама.',
                ['zapara'], ['date' => ['type' => 'string', 'description' => 'День, ГГГГ-ММ-ДД.']],
                function (Args $args): array {
                    $date = $args->date('date', '');
                    if ($date === '') {
                        throw new ToolError('date: нужна дата в виде ГГГГ-ММ-ДД.');
                    }
                    $day = $this->get(\ApiPosterZaparaModel::class)->strictDay($date);
                    return [
                        'date' => $date,
                        'day_of_week' => $day['dow'],
                        'checks_by_hour' => $day['counts_by_hour_checks'],
                        'dishes_by_hour' => $day['counts_by_hour_dishes'],
                        'bar_dishes_by_hour' => $day['counts_by_hour_bar'],
                        'kitchen_dishes_by_hour' => $day['counts_by_hour_kitchen'],
                        'totals' => [
                            'checks' => $day['total_checks'],
                            'dishes' => $day['total_dishes'],
                            'bar_dishes' => $day['total_bar'],
                            'kitchen_dishes' => $day['total_kitchen'],
                        ],
                    ];
                }, ['date']),
            new Tool('zapara_range', 'Запара: период по дням недели',
                'Число чеков по дням недели (1 = понедельник) и часам открытия с 9 до 23 за период до 31 дня. Считаются чеки в любом статусе, поэтому сумма может отличаться от zapara_day.',
                ['zapara'], Args::RANGE,
                function (Args $args): array {
                    $period = $args->range();
                    $data = $this->get(\ApiPosterZaparaModel::class)->strictData($period->from, $period->to);
                    return [
                        'date_from' => $period->from,
                        'date_to' => $period->to,
                        'checks_by_weekday_and_hour' => $data['counts_by_dow'],
                        'total_checks' => $data['total'],
                    ];
                }),
        ];
    }
}
