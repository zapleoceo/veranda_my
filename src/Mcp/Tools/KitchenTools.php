<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Services\KitchenOnlineService;
use App\Services\RawdataService;

/** Кухня: что готовится сейчас и сколько ждали. */
final class KitchenTools extends AbstractToolset
{
    private const STATIONS = ['all', 'kitchen', 'bar'];

    public function tools(): array
    {
        $station = ['type' => 'string', 'enum' => self::STATIONS, 'description' => 'Кухня, бар или всё. По умолчанию всё.'];
        return [
            new Tool('kitchen_now', 'Кухня сейчас',
                'Блюда, которые сейчас готовятся: стол, официант, когда отправлено. wait_limit_minutes — после скольких минут это считается долгим.',
                ['kitchen_online'], ['station' => $station],
                function (Args $a): array {
                    $kitchen = $this->get(KitchenOnlineService::class);
                    $meta    = $kitchen->getMeta();
                    return [
                        'last_sync'          => $meta['last_sync'],
                        'wait_limit_minutes' => $kitchen->getWaitLimitMinutes(),
                        'items'              => $kitchen->getOpenItems($a->oneOf('station', self::STATIONS, 'all'), $meta['use_logical_close']),
                    ];
                }),

            new Tool('kitchen_receipts', 'Кухня: чеки и время готовки',
                'Чеки за период с блюдами и временем ожидания в секундах. Не больше 2000 блюд за раз: для длинного периода запрашивайте по дням.',
                ['rawdata'], Args::RANGE + [
                    'station' => $station,
                    'status'  => ['type' => 'string', 'enum' => ['all', 'open', 'closed'], 'description' => 'Какие чеки. По умолчанию все.'],
                ],
                function (Args $a): array {
                    $range = $a->range();
                    $data  = $this->get(RawdataService::class);
                    return [
                        'range'     => $range->asArray(),
                        'last_sync' => $data->getLastSyncLabel(),
                        'receipts'  => array_map([self::class, 'compact'], $data->getReceipts([
                            'dateFrom' => $range->from, 'dateTo' => $range->to,
                            'station'  => $a->oneOf('station', self::STATIONS, 'all'),
                            'status'   => $a->oneOf('status', ['all', 'open', 'closed'], 'all'),
                        ])),
                    ];
                }),
        ];
    }

    /** Только нужное для вопроса «сколько ждали»: полные строки не помещаются в ответ клиента. */
    private static function compact(array $receipt): array
    {
        $receipt['items'] = array_map(static fn (array $i): array => array_filter([
            'dish'         => $i['dish_name'],
            'station'      => $i['station'],
            'sent'         => substr($i['sent_at'], 11, 5),
            'ready'        => substr($i['ready_at'], 11, 5),
            'wait_seconds' => $i['wait_seconds'],
            'excluded'     => $i['excluded'] === 1,
        ], static fn (mixed $v): bool => $v !== '' && $v !== false), $receipt['items']);
        return $receipt;
    }
}
