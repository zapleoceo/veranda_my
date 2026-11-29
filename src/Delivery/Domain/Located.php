<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

use App\OnlineOrder\Domain\GeoPoint;

/** A delivery point and whether it is the exact spot or only the street. */
final class Located
{
    public function __construct(
        public readonly GeoPoint $point,
        public readonly bool     $exact,
    ) {}

    public function toJson(): array
    {
        return ['lat' => $this->point->lat, 'lng' => $this->point->lng, 'address' => (string)$this->point->address, 'exact' => $this->exact];
    }
}
