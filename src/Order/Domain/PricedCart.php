<?php

declare(strict_types=1);

namespace App\Order\Domain;

/**
 * A fully priced cart. Totals are derived from the lines, never stored
 * separately, so they cannot drift apart.
 */
final class PricedCart
{
    /** @param PricedLine[] $lines */
    public function __construct(public readonly array $lines) {}

    public function totalVnd(): int
    {
        return array_sum(array_map(static fn(PricedLine $l) => $l->sumVnd, $this->lines));
    }

    /** Sum of the lines a client discount may apply to. */
    public function discountableVnd(): int
    {
        $sum = 0;
        foreach ($this->lines as $l) {
            if ($l->isDiscountable()) $sum += $l->sumVnd;
        }
        return $sum;
    }

    /** Discount amount for a percentage, rounded to whole VND. */
    public function discountVnd(float $percent): int
    {
        if ($percent <= 0) return 0;
        $percent = min(100.0, $percent);
        return (int)round($this->discountableVnd() * $percent / 100);
    }

    public function totalAfterDiscountVnd(float $percent): int
    {
        return $this->totalVnd() - $this->discountVnd($percent);
    }

    /** @return string[] labels in line order */
    public function labels(): array
    {
        return array_map(static fn(PricedLine $l) => $l->label, $this->lines);
    }

    /** @return CartLine[] */
    public function cartLines(): array
    {
        return array_map(static fn(PricedLine $l) => $l->line, $this->lines);
    }
}
