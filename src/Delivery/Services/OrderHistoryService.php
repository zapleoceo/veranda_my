<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\GuestDirectoryInterface;
use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\GuestProfile;
use App\Delivery\Domain\OrderLine;
use App\Delivery\Domain\OrderStage;
use App\Delivery\Domain\TelegramUser;
use App\Infrastructure\Logger;

/**
 * «My orders»: Mini App orders still on the way, then every closed check
 * of the guest's Poster card — delivery and dine-in alike — so «Repeat»
 * works for the borscht they had at the table last week too.
 */
final class OrderHistoryService
{
    private const HISTORY_DAYS = 180;

    public function __construct(
        private readonly GuestOrderRepositoryInterface $orders,
        private readonly GuestDirectoryInterface       $directory,
        private readonly OrderTrackingService          $tracking,
        private readonly GuestMenuService              $menu,
    ) {}

    public function forGuest(TelegramUser $user, ?GuestProfile $profile, \DateTimeImmutable $now): array
    {
        $live = []; $ownTx = [];
        foreach ($this->orders->forUser($user->id, 20) as $o) {
            if ($o->transactionId !== null) $ownTx[$o->transactionId] = true;
            [$stage, $progress, $load] = $this->tracking->evaluate($o, $now);
            if (OrderStage::isFinal($stage) && $o->createdAt < $now->modify('-1 day')) continue;
            $live[] = [
                'id'         => $o->id,
                'stage'      => $stage,
                'mode'       => $o->mode,
                'amount_vnd' => $o->payableVnd(),
                'created_at' => $o->createdAt->format(DATE_ATOM),
                'eta'        => OrderStage::eta($o, $stage, $progress, $now, $load)?->format(DATE_ATOM),
                'items'      => array_map(static fn(OrderLine $l) => [
                    'product_id' => $l->productId, 'name' => $l->name, 'qty' => $l->qty, 'photo' => $l->photo,
                ], $o->lines),
            ];
        }

        $past = [];
        if ($profile !== null) {
            try {
                $catalog = $this->menu->catalog();
                $checks = $this->directory->checks($profile->clientId, $now->modify('-' . self::HISTORY_DAYS . ' days'), $now);
                foreach (array_slice($checks, 0, 30) as $c) {
                    if (isset($ownTx[$c['transaction_id']]) && $c['closed_at'] >= $now->modify('-1 day')->format('Y-m-d H:i:s')) {
                        continue; // shown above while fresh
                    }
                    $past[] = [
                        'transaction_id' => $c['transaction_id'],
                        'closed_at'      => $c['closed_at'],
                        'sum_vnd'        => $c['sum_vnd'],
                        'kind'           => match ($c['service_mode']) { 3 => 'delivery', 2 => 'pickup', default => 'hall' },
                        'items'          => array_map(static function (array $p) use ($catalog): array {
                            $item = $catalog[$p['product_id']] ?? null;
                            return [
                                'product_id' => $p['product_id'],
                                'name'       => $item?->name ?? ($p['name'] !== '' ? $p['name'] : '—'),
                                'qty'        => $p['count'],
                                'photo'      => $item?->photoUrl ?? '',
                                'available'  => $item !== null,
                            ];
                        }, $c['products']),
                    ];
                }
            } catch (\Throwable $e) {
                try { Logger::get()->warning('[tma/history] poster unavailable', ['err' => $e->getMessage()]); }
                catch (\Throwable) {}
            }
        }

        return ['live' => $live, 'past' => $past];
    }
}
