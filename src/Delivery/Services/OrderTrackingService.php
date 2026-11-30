<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Contracts\KitchenStatsInterface;
use App\Delivery\Contracts\PosterOrderFeedInterface;
use App\Delivery\Domain\DishProgress;
use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\KitchenProgress;
use App\Delivery\Domain\OrderStage;
use App\Infrastructure\Logger;

/**
 * Live state of a Mini App order: refreshes it from Poster (incoming order
 * → check → Kitchen Kit events) at most every {@see REFRESH_SEC} seconds,
 * reconciles a pending QR payment, then describes it for the guest.
 */
final class OrderTrackingService
{
    public const REFRESH_SEC = 20;

    public function __construct(
        private readonly GuestOrderRepositoryInterface $orders,
        private readonly PosterOrderFeedInterface      $poster,
        private readonly KitchenStatsInterface         $stats,
        private readonly GuestPaymentService           $payments,
        private readonly StageNotifier                 $notifier,
        /** With the owner's rules a 0 fee is free delivery, not «ask the manager». */
        private readonly ?\App\Delivery\Infrastructure\DeliveryRules $rules = null,
    ) {}

    /** Refresh (when stale) and describe. */
    public function track(GuestOrder $o, \DateTimeImmutable $now): array
    {
        $o = $this->refresh($o, $now);
        [$stage, $progress, $load] = $this->evaluate($o, $now);
        $this->notifier->stageReached($o, $stage, $progress, $now, $load);
        return $this->describe($o, $stage, $progress, $now, $load);
    }

    /** Pull Poster state and payments into the order; never throws. */
    public function refresh(GuestOrder $o, \DateTimeImmutable $now, bool $force = false): GuestOrder
    {
        if ($o->state !== GuestOrder::STATE_PLACED || $o->incomingOrderId === null) return $o;

        if ($o->needsPayment()) {
            try {
                // Orders placed before prepay-only (pay after placing).
                foreach ($this->payments->reconcile($now, [$o]) as $paid) {
                    $o = $paid;
                }
            } catch (\Throwable $e) {
                $this->warn('payment reconcile failed', $o, $e);
            }
        }

        $fresh = $o->syncedAt !== null && $now->getTimestamp() - $o->syncedAt->getTimestamp() < self::REFRESH_SEC;
        if (!$force && $fresh) return $o;
        if ($o->transactionStatus === OrderStage::CHECK_CLOSED || $o->transactionStatus === OrderStage::CHECK_DELETED
            || $o->incomingStatus === OrderStage::INCOMING_REJECTED) {
            return $o; // finished: Poster won't change any more
        }

        try {
            $incoming = $this->poster->incomingOrder($o->incomingOrderId);
            if ($incoming === null) return $o;
            $txId = $incoming['transaction_id'];
            $check = $txId !== null ? $this->poster->check($txId) : null;
            $o = $o->withTracking(
                $incoming['status'],
                $txId,
                $check['status'] ?? null,
                $check['instances'] ?? $o->kitchen,
                $now,
            );
            $this->orders->saveTracking($o);
        } catch (\Throwable $e) {
            $this->warn('poster refresh failed', $o, $e);
        }
        return $o;
    }

    /** @return array{0:string,1:KitchenProgress,2:float} stage, kitchen progress, load factor */
    public function evaluate(GuestOrder $o, \DateTimeImmutable $now): array
    {
        $load = 1.0;
        try {
            $load = OrderStage::loadFactor($this->stats->dishesCooking());
        } catch (\Throwable) {
            // kitchen stats are a nice-to-have for the estimate
        }
        $progress = KitchenProgress::compute($o->lines, $o->kitchen, $o->isAccepted(), $now, $load);
        return [OrderStage::resolve($o, $progress), $progress, $load];
    }

    public function describe(GuestOrder $o, string $stage, KitchenProgress $k, \DateTimeImmutable $now, float $load): array
    {
        $eta = OrderStage::eta($o, $stage, $k, $now, $load);
        $out = [
            'id'               => $o->id,
            'reference'        => $o->reference(),
            'stage'            => $stage,
            'mode'             => $o->mode,
            'pay_method'       => $o->payMethod,
            'paid'             => $o->isPaid(),
            // What the guest pays (food + delivery); food alone in food_vnd.
            'amount_vnd'       => $o->payableVnd(),
            'food_vnd'         => $o->amountVnd,
            'discount_pct'     => $o->discountPct,
            'delivery_fee_vnd' => $o->deliveryFeeVnd,
            // 0 on a delivery = no tariff for this point: the manager agrees it.
            'delivery_fee_known' => $o->mode !== GuestOrder::MODE_DELIVERY || $o->deliveryFeeVnd > 0 || $this->rules !== null,
            'address'          => $o->addressText,
            // The confirmed point with ready-made map links (same pair for guest and courier).
            'point'            => $o->mapPoint(),
            'created_at'       => $o->createdAt->format(DATE_ATOM),
            'scheduled_at'     => $o->scheduledAt?->format(DATE_ATOM),
            'paid_at'          => $o->paidAt?->format(DATE_ATOM),
            'accepted'         => $o->isAccepted(),
            'eta'              => $eta?->format(DATE_ATOM),
            'eta_min'          => $eta !== null ? max(0, (int)ceil(($eta->getTimestamp() - $now->getTimestamp()) / 60)) : null,
            'kitchen_min'      => $k->remainingMin(),
            'progress'         => round($k->progress(), 3),
            'dishes'           => array_map(static fn(DishProgress $d) => $d->toJson(), $k->dishes),
            'payment'          => null,
            'pay_until'        => null,
            'can_cancel'       => false,
        ];
        if ($stage === OrderStage::AWAIT_PAYMENT) {
            $out['payment'] = $this->payments->view($o);
            // Prepaid orders of the Mini App wait PAY_WINDOW_MIN for the money.
            if ($o->state === GuestOrder::STATE_AWAITING) {
                $out['pay_until'] = $o->createdAt->modify('+' . StageNotifier::PAY_WINDOW_MIN . ' minutes')->format(DATE_ATOM);
                $out['can_cancel'] = true;
            }
        }
        return $out;
    }

    private function warn(string $msg, GuestOrder $o, \Throwable $e): void
    {
        try { Logger::get()->warning('[tma/track] ' . $msg, ['order' => $o->id, 'err' => $e->getMessage()]); }
        catch (\Throwable) { error_log('[tma/track] ' . $msg . ': ' . $e->getMessage()); }
    }
}
