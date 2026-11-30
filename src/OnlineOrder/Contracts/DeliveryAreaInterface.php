<?php

declare(strict_types=1);

namespace App\OnlineOrder\Contracts;

use App\OnlineOrder\Domain\DeliveryQuote;
use App\OnlineOrder\Domain\GeoPoint;

/**
 * A delivery area drawn by the owner (a polygon) with its own flat price,
 * used instead of «radius + courier tariff» where it is configured.
 */
interface DeliveryAreaInterface
{
    public function contains(GeoPoint $point): bool;

    /** Quote for a point already known to be inside; fee before the free threshold. */
    public function quote(GeoPoint $point): DeliveryQuote;
}
