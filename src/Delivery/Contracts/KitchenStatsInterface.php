<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

/**
 * What our own kitchen analytics (table kitchen_stats) know about speed.
 */
interface KitchenStatsInterface
{
    /** @return array<int,int> product id → typical minutes from «sent» to «Готово» */
    public function prepMinutes(): array;

    /** Dishes sent to the kitchen and not ready yet right now. */
    public function dishesCooking(): int;

    /** @return int[] product ids ordered most often in the last 30 days, best first */
    public function popularDishes(int $limit): array;
}
