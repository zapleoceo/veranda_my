<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\OrderLine;

interface GuestOrderRepositoryInterface
{
    /**
     * Reserve an order number before writing to Poster, so the payment
     * reference (VR<id>) can go into the Poster comment.
     *
     * @param OrderLine[] $lines
     */
    public function reserve(
        int $tgUserId,
        int $clientId,
        string $mode,
        string $payMethod,
        int $amountVnd,
        float $discountPct,
        int $deliveryFeeVnd,
        string $addressText,
        int $travelMin,
        array $lines,
        ?\DateTimeImmutable $scheduledAt,
        \DateTimeImmutable $now,
    ): int;

    public function markPlaced(int $id, int $incomingOrderId): void;

    public function markFailed(int $id): void;

    public function find(int $id): ?GuestOrder;

    /** @return GuestOrder[] newest first, placed orders only */
    public function forUser(int $tgUserId, int $limit): array;

    /** Orders this Telegram account placed (or tried to) since $since — for throttling. */
    public function countSince(int $tgUserId, \DateTimeImmutable $since): int;

    /** @return GuestOrder[] QR orders still waiting for money, created after $since */
    public function awaitingPayment(\DateTimeImmutable $since): array;

    /** @return GuestOrder[] placed orders that are not finished yet, created after $since */
    public function active(\DateTimeImmutable $since): array;

    /** Sets paid_at once; returns false when it was already paid (no double credit). */
    public function markPaid(int $id, int $sepayId, \DateTimeImmutable $paidAt): bool;

    public function saveTracking(GuestOrder $order): void;

    /**
     * Record the stage the guest was told about. Returns true only for the
     * caller that actually changed it, so two concurrent pollers (guest +
     * cron) never send the same message twice.
     */
    public function setNotifiedStage(int $id, string $stage): bool;
}
