<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * Where a Mini App order is, from the guest's point of view, and when it
 * is expected. Pure: every input is passed in.
 *
 * Poster facts used (verified live):
 *   incomingOrders status 0 = new (waiting for the manager), 1 = accepted
 *   into a check, 7 = rejected;
 *   transaction (check) status 1 = open, 2 = closed, 3 = deleted.
 */
final class OrderStage
{
    public const FAILED        = 'failed';
    public const AWAIT_PAYMENT = 'await_payment';
    public const CONFIRMING    = 'confirming';
    public const COOKING       = 'cooking';
    public const READY         = 'ready';
    public const DONE          = 'done';
    public const CANCELED      = 'canceled';

    public const INCOMING_ACCEPTED = 1;
    public const INCOMING_REJECTED = 7;
    public const CHECK_CLOSED      = 2;
    public const CHECK_DELETED     = 3;

    /** Minutes from «ready» to the guest's door, on top of the drive. */
    private const HANDOVER_MIN = 5;
    /** Minutes the manager typically needs to accept a new order. */
    private const ACCEPT_MIN = 3;

    public static function resolve(GuestOrder $o, KitchenProgress $k): string
    {
        if ($o->state === GuestOrder::STATE_FAILED) return self::FAILED;
        // Prepaid flow, before Poster: waiting for money, then handing over.
        if ($o->state === GuestOrder::STATE_EXPIRED && !$o->isPaid()) return self::CANCELED;
        if (in_array($o->state, [GuestOrder::STATE_AWAITING, GuestOrder::STATE_EXPIRED], true)) {
            return $o->isPaid() ? self::CONFIRMING : self::AWAIT_PAYMENT;
        }
        if ($o->incomingStatus === self::INCOMING_REJECTED || $o->transactionStatus === self::CHECK_DELETED) {
            return self::CANCELED;
        }
        if ($o->transactionStatus === self::CHECK_CLOSED) return self::DONE;
        if ($o->needsPayment()) return self::AWAIT_PAYMENT;
        if (!$o->isAccepted()) return self::CONFIRMING;
        return $k->allReady() ? self::READY : self::COOKING;
    }

    public static function isFinal(string $stage): bool
    {
        return in_array($stage, [self::DONE, self::CANCELED, self::FAILED], true);
    }

    /**
     * Expected moment the guest gets the food: at the door for delivery,
     * ready at the counter for pickup. Null once the order is finished.
     * Before the kitchen starts, the slowest dish's typical prep time is used.
     */
    public static function eta(GuestOrder $o, string $stage, KitchenProgress $k, \DateTimeImmutable $now, float $loadFactor = 1.0): ?\DateTimeImmutable
    {
        if (self::isFinal($stage)) return null;

        $kitchenMin = match ($stage) {
            self::AWAIT_PAYMENT, self::CONFIRMING => self::ACCEPT_MIN + (int)ceil(self::maxPrep($o) * max(1.0, $loadFactor)),
            self::COOKING => $k->remainingMin(),
            default       => 0,
        };
        $afterKitchen = $o->mode === GuestOrder::MODE_DELIVERY ? self::HANDOVER_MIN + max(0, $o->travelMin) : 0;
        $eta = $now->modify('+' . ($kitchenMin + $afterKitchen) . ' minutes');

        if ($o->scheduledAt !== null && $o->scheduledAt > $eta) {
            $eta = $o->scheduledAt;
        }
        return $eta;
    }

    private static function maxPrep(GuestOrder $o): int
    {
        $max = 0;
        foreach ($o->lines as $l) {
            if ($l->cooked) $max = max($max, $l->prepMin);
        }
        return $max;
    }

    /**
     * Busy kitchen → slower dishes. Up to 8 dishes in progress is normal;
     * every one above that adds 5%, capped at +50%.
     */
    public static function loadFactor(int $dishesCooking): float
    {
        return 1.0 + min(0.5, max(0, $dishesCooking - 8) * 0.05);
    }
}
