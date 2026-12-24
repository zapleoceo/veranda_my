<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Delivery\Http\StopListController;
use App\Delivery\Services\DishStopService;
use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;

/** Стоп-лист блюд. */
final class StopListTools extends AbstractToolset
{
    /** Те же права, что в DishStopService::allowed(). */
    public const PERMISSIONS = ['admin', 'stoplist', 'telegram_ack', 'exclude_toggle'];

    public function tools(): array
    {
        $row = [StopListController::class, 'row'];
        return [
            new Tool('stoplist_active', 'Стоп-лист сейчас',
                'Блюда, которые сейчас на стопе. mode: courier — не доставляем, not_cooking — не готовим совсем. from и until — Unix-время.',
                self::PERMISSIONS, [],
                fn () => ['active' => array_map($row, $this->get(DishStopService::class)->activeRows())]),

            new Tool('stoplist_history', 'История стоп-листа',
                'Завершённые стопы, сначала новые, по 20. Дальше — передайте id последней строки в before_id.',
                self::PERMISSIONS,
                ['before_id' => ['type' => 'integer', 'description' => 'Показать стопы старше этого id.']],
                fn (Args $a) => ['rows' => array_map($row,
                    $this->get(DishStopService::class)->endedPage($a->int('before_id', 0) ?: null, StopListController::PAGE))]),
        ];
    }
}
