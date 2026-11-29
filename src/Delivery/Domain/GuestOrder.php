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
    public const STATE_PLACED   = 'placed';
    public const STATE_FAILED   = 'failed';

    public const MODE_DELIVERY = 'delivery';
    public const MODE_PICKUP   = 'pickup';

    public const PAY_QR   = 'qr';
    public const PAY_CASH = 'cash';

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
    ) {}

    public function reference(): string
    {
        return PaymentReference::for($this->id);
    }

    public function isPaid(): bool
    {
        return $this->paidAt !== null;
    }

    public function needsPayment(): bool
    {
        return $this->payMethod === self::PAY_QR && $this->paidAt === null;
    }

    public function isAccepted(): bool
    {
        return $this->transactionId !== null && $this->transactionId > 0;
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
            $kitchen, $syncedAt, $this->notifiedStage,
        );
    }

    public function withPaidAt(\DateTimeImmutable $paidAt): self
    {
        return new self(
            $this->id, $this->tgUserId, $this->clientId, $this->state, $this->mode, $this->payMethod, $this->amountVnd,
            $this->discountPct, $this->deliveryFeeVnd, $this->addressText, $this->travelMin, $this->lines, $this->createdAt,
            $this->scheduledAt, $this->incomingOrderId, $paidAt, $this->incomingStatus, $this->transactionId,
            $this->transactionStatus, $this->kitchen, $this->syncedAt, $this->notifiedStage,
        );
    }
}
