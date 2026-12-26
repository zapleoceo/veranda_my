<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Mcp\Services\ReservationLayoutReader;

/** Same additional permission as the two reservation hall/table endpoints. */
final class ReservationLayoutTools extends AbstractToolset
{
    public function tools(): array
    {
        $spot = ['spot_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Configured restaurant spot ID.']];
        return [
            new Tool('reservation_halls', 'Залы для брони',
                'Залы настроенного заведения Poster. Только чтение.',
                ['vposter_button', 'admin'], $spot,
                function (Args $a): array {
                    $spotId = $a->int('spot_id');
                    return $this->get(ReservationLayoutReader::class)->halls($spotId);
                },
                required: ['spot_id'], requiredPermissions: ['reservations']),
            new Tool('reservation_tables', 'Столы для брони',
                'Столы выбранного зала: ID Poster, подписи и сохранённый флаг бронирования. Не проверяет занятость.',
                ['vposter_button', 'admin'], $spot + [
                    'hall_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Hall ID from reservation_halls.'],
                ],
                function (Args $a): array {
                    $spotId = $a->int('spot_id');
                    $hallId = $a->int('hall_id');
                    return $this->get(ReservationLayoutReader::class)->tables($spotId, $hallId);
                },
                required: ['spot_id', 'hall_id'], requiredPermissions: ['reservations']),
        ];
    }
}
