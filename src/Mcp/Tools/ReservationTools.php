<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Mcp\Domain\ToolError;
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
            new Tool('reservation_get', 'Бронь по ID',
                'Получить одну действующую бронь без имени, контактов, комментариев и QR.',
                ['reservations'],
                ['reservation_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID брони.']],
                function (Args $a): array {
                    $id = $a->int('reservation_id');
                    $row = $this->get(ReservationsService::class)->getReservation($id);
                    // Match the list API: only rows with SQL NULL deleted_at are visible.
                    if (!is_array($row) || !array_key_exists('deleted_at', $row) || $row['deleted_at'] !== null) {
                        throw new ToolError('Reservation not found.');
                    }
                    return ['reservation' => array_intersect_key($row, array_flip(self::FIELDS))];
                },
                required: ['reservation_id']),
        ];
    }
}
