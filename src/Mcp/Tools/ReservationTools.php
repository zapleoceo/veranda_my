<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Services\ReservationsService;

/** Брони с сайта. */
final class ReservationTools extends AbstractToolset
{
    /** Без служебных полей (QR, id сообщений и мессенджеров). */
    private const FIELDS = [
        'id', 'start_time', 'duration', 'guests', 'table_num', 'table_label', 'hall_id', 'name', 'phone', 'whatsapp_phone',
        'tg_username', 'comment', 'preorder_text', 'preorder_ru', 'total_amount', 'lang', 'guest_messenger',
        'is_poster_pushed', 'poster_id', 'created_at', 'deleted_at', 'deleted_by',
    ];

    public function tools(): array
    {
        return [
            new Tool('reservations_list', 'Брони',
                'Брони с сайта на выбранные дни: время, гости, стол, контакты, предзаказ.',
                ['reservations'],
                Args::RANGE + ['include_deleted' => ['type' => 'boolean', 'description' => 'Показать и удалённые. По умолчанию нет.']],
                function (Args $a): array {
                    $range = $a->range();
                    $rows  = $this->get(ReservationsService::class)
                        ->getReservationsList($range->from, $range->to, $a->bool('include_deleted'), 'start_time', 'asc');
                    $keep  = array_flip(self::FIELDS);
                    return ['range' => $range->asArray(), 'reservations' => array_map(static fn (array $r) => array_intersect_key($r, $keep), $rows)];
                }),
        ];
    }
}
