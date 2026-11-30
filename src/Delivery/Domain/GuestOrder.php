<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * A Mini App order as we track it (table tma_orders). Poster stays the
 * source of truth for the order itself; this record only carries what Poster
 * doesn't: who placed it in Telegram, the QR payment, and the last kitchen
 * snapshot we fetched.
 */
final class GuestOrder
{
    public const STATE_CREATING = 'creating';
    /** Prepaid flow: ours only, waiting for the transfer; Poster knows nothing yet. */
    public const STATE_AWAITING = 'awaiting';
    /** Not paid in time; never reached Poster. A late transfer still revives it. */
    public const STATE_EXPIRED  = 'expired';
    public const STATE_PLACED   = 'placed';
    public const STATE_FAILED   = 'failed';

    public const MODE_DELIVERY = 'delivery';
    public const MODE_PICKUP   = 'pickup';

    public const PAY_QR   = 'qr';
    public const PAY_CASH = 'cash';
    /** From the guest's Poster deposit (ewallet): the cashier closes the check with it. */
    public const PAY_DEPOSIT = 'wallet';

    /** @param OrderLine[] $lines */
    public function __construct(
        public readonly int                 $id,
        public readonly int                 $tgUserId,
        public readonly int                 $clientId,
        public readonly string              $state,
        public readonly string              $mode,
        public readonly string              $payMethod,
        public readonly int                 $amountVnd,
        public readonly float               $discountPct,
        public readonly int                 $deliveryFeeVnd,
        public readonly string              $addressText,
        public readonly int                 $travelMin,
        public readonly array               $lines,
        public readonly \DateTimeImmutable  $createdAt,
        public readonly ?\DateTimeImmutable $scheduledAt = null,
        public readonly ?int                $incomingOrderId = null,
        public readonly ?\DateTimeImmutable $paidAt = null,
        public readonly ?int                $incomingStatus = null,
        public readonly ?int                $transactionId = null,
        public readonly ?int                $transactionStatus = null,
        /** @var array<int, list<array{sent:?string,ready:?string,was_deleted:bool}>> */
        public readonly array               $kitchen = [],
        public readonly ?\DateTimeImmutable $syncedAt = null,
        public readonly string              $notifiedStage = '',
        /** The confirmed delivery point; kept on the order even if the saved address is removed. */
        public readonly ?float              $destLat = null,
        public readonly ?float              $destLng = null,
    ) {}

    /** What the guest pays: food (after discount) plus delivery. */
    public function payableVnd(): int
    {
        return $this->amountVnd + max(0, $this->deliveryFeeVnd);
    }

    /** @return ?array map links for the delivery point, null for pickup / no point */
    public function mapPoint(): ?array
    {
        if ($this->mode !== self::MODE_DELIVERY || $this->destLat === null || $this->destLng === null) return null;
        return MapLinks::for($this->destLat, $this->destLng);
    }

    public function reference(): string
    {
        return PaymentReference::for($this->id);
    }

    public function isPaid(): bool
    {
        return $this->paidAt !== null;
    }

    /** Paid, but not yet written to Poster (or the write failed and is retried). */
    public function isReadyToSubmit(): bool
    {
        return in_array($this->state, [self::STATE_AWAITING, self::STATE_EXPIRED], true) && $this->paidAt !== null;
    }

    public function needsPayment(): bool
    {
        return $this->payMethod === self::PAY_QR && $this->paidAt === null;
    }

    /**
     * The manager took the order. Poster opens a check for an incoming order
     * the moment it arrives (seen on prod: status 0 «new» with a check, shift
     * closed), so a check alone proves nothing. Accepted = incoming status 1,
     * or the kitchen has already got something from it.
     */
    public function isAccepted(): bool
    {
        if ($this->incomingStatus === OrderStage::INCOMING_ACCEPTED) return true;
        foreach ($this->kitchen as $portions) {
            foreach ((array)$portions as $p) {
                if (is_array($p) && !empty($p['sent'])) return true;
            }
        }
        return false;
    }

    public function itemsCount(): float
    {
        return array_sum(array_map(static fn(OrderLine $l) => $l->qty, $this->lines));
    }

    /** A copy with fresher Poster state (immutable update). */
    public function withTracking(?int $incomingStatus, ?int $transactionId, ?int $transactionStatus, array $kitchen, \DateTimeImmutable $syncedAt): self
    {
        return new self(
            $this->id, $this->tgUserId, $this->clientId, $this->state, $this->mode, $this->payMethod, $this->amountVnd,
            $this->discountPct, $this->deliveryFeeVnd, $this->addressText, $this->travelMin, $this->lines, $this->createdAt,
            $this->scheduledAt, $this->incomingOrderId, $this->paidAt, $incomingStatus, $transactionId, $transactionStatus,
            $kitchen, $syncedAt, $this->notifiedStage, $this->destLat, $this->destLng,
        );
    }

    public function withPaidAt(\DateTimeImmutable $paidAt): self
    {
        return new self(
            $this->id, $this->tgUserId, $this->clientId, $this->state, $this->mode, $this->payMethod, $this->amountVnd,
            $this->discountPct, $this->deliveryFeeVnd, $this->addressText, $this->travelMin, $this->lines, $this->createdAt,
            $this->scheduledAt, $this->incomingOrderId, $paidAt, $this->incomingStatus, $this->transactionId,
            $this->transactionStatus, $this->kitchen, $this->syncedAt, $this->notifiedStage, $this->destLat, $this->destLng,
        );
    }
}
