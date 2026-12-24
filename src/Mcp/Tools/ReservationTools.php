<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Services\ReservationsService;

/** Брони с сайта. */
final class ReservationTools extends AbstractToolset
{
    /**
     * Без личных данных гостя: имени, телефона, мессенджеров и свободного
     * комментария. Отдавать ли их в Claude, решает владелец.
     */
    private const FIELDS = [
        'id', 'start_time', 'duration', 'guests', 'table_num', 'table_label', 'hall_id',
        'total_amount', 'lang', 'is_poster_pushed', 'poster_id', 'created_at',
    ];

    public function tools(): array
    {
        return [
            new Tool('reservations_list', 'Брони',
                'Брони с сайта на выбранные дни: время, число гостей, стол, сумма предзаказа. Имён и контактов гостей здесь нет.',
                ['reservations'],
                Args::RANGE,
                function (Args $a): array {
                    $range = $a->range();
                    $rows  = $this->get(ReservationsService::class)
                        ->getReservationsList($range->from, $range->to, false, 'start_time', 'asc');
                    $keep  = array_flip(self::FIELDS);
                    return ['range' => $range->asArray(), 'reservations' => array_map(static fn (array $r) => array_intersect_key($r, $keep), $rows)];
                }),
        ];
    }
}
