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
        string $state = GuestOrder::STATE_CREATING,
        ?array $draft = null,
        ?float $destLat = null,
        ?float $destLng = null,
    ): int;

    /** What to send to Poster once a prepaid order's transfer arrives. */
    public function draft(int $id): ?array;

    /** Unpaid prepaid order ran out of time; false if it got paid meanwhile. */
    public function markExpired(int $id): bool;

    /** @return GuestOrder[] prepaid orders not paid in time, created before $before */
    public function unpaidAwaiting(\DateTimeImmutable $before): array;

    /** @return GuestOrder[] paid but not yet in Poster (first try or a retry) */
    public function readyToSubmit(\DateTimeImmutable $since): array;

    public function markPlaced(int $id, int $incomingOrderId): void;

    /**
     * Exclusive right to write a paid order to Poster (the cron and the
     * guest's poll may race); false when someone else holds it.
     */
    public function lockSubmit(int $id): bool;

    public function unlockSubmit(int $id): void;

    public function markFailed(int $id): void;

    public function find(int $id): ?GuestOrder;

    /** @return GuestOrder[] newest first: placed, awaiting payment and expired */
    public function forUser(int $tgUserId, int $limit): array;

    /** Orders this Telegram account placed (or tried to) since $since — for throttling. */
    public function countSince(int $tgUserId, \DateTimeImmutable $since): int;

    /**
     * VND of this card's deposit orders sent to Poster since $since whose
     * check is not closed yet: Poster takes the money off the deposit only
     * when the cashier closes the check, so until then it is spoken for.
     */
    public function depositInFlight(int $clientId, \DateTimeImmutable $since): int;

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
