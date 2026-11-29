<?php

declare(strict_types=1);

namespace App\OnlineOrder\Domain;

use App\Order\Domain\CartLine;

/**
 * Everything one Poster incomingOrders.createIncomingOrder call needs,
 * independent of which checkout produced it (/onlineorder, /order).
 *
 * Poster service modes: 1 = dine-in, 2 = takeaway (pickup), 3 = delivery.
 */
final class IncomingOrderDraft
{
    public const MODE_PICKUP   = 2;
    public const MODE_DELIVERY = 3;

    /**
     * @param CartLine[] $lines
     */
    public function __construct(
        public readonly string           $phone,
        public readonly string           $firstName,
        public readonly string           $lastName,
        public readonly int              $serviceMode,
        public readonly array            $lines,
        public readonly string           $comment,
        public readonly ?DeliveryAddress $address = null,
        public readonly int              $deliveryPriceVnd = 0,
        public readonly int              $clientId = 0,
        public readonly ?string          $email = null,
        public readonly ?\DateTimeImmutable $deliveryTime = null,
        /** Already paid by transfer (Mini App prepay): Poster marks the order prepaid. */
        public readonly int              $prepaidVnd = 0,
    ) {
        if (!in_array($serviceMode, [self::MODE_PICKUP, self::MODE_DELIVERY], true)) {
            throw new \InvalidArgumentException('unsupported_service_mode');
        }
        if ($serviceMode === self::MODE_DELIVERY && ($address === null || !$address->isValid())) {
            throw new \InvalidArgumentException('address_required');
        }
        if (!$lines) {
            throw new \InvalidArgumentException('cart_empty');
        }
        if ($clientId <= 0 && !CustomerInfo::phoneIsPlausible($phone)) {
            throw new \InvalidArgumentException('phone_invalid');
        }
    }
}
