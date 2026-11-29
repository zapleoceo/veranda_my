<?php

declare(strict_types=1);

namespace App\Order\Domain;

/**
 * One cart line after server-side pricing against the live Poster menu.
 * Money in whole VND.
 */
final class PricedLine
{
    public function __construct(
        public readonly CartLine $line,
        public readonly MenuItem $item,
        public readonly int      $unitVnd,
        public readonly int      $sumVnd,
        public readonly string   $label,
    ) {}

    /** Poster's nodiscount flag keeps client/group discounts off this line. */
    public function isDiscountable(): bool
    {
        return !$this->item->noDiscount;
    }
}
