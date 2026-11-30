<?php

declare(strict_types=1);

namespace App\Order\Services;

use App\Order\Domain\CartLine;
use App\Order\Domain\MenuItem;
use App\Order\Domain\PricedCart;
use App\Order\Domain\PricedLine;

/**
 * Authoritative cart pricing against the live Poster menu, shared by every
 * customer-facing checkout (/onlineorder, /order). Client-sent prices are
 * never trusted: ids are looked up in the catalog and unknown ids rejected.
 *
 * Poster semantics:
 *   - a chosen modifier option (dish variant) REPLACES the base price;
 *   - add-on modifications ADD price × count;
 *   - line sum = (unit + add-ons) × count, rounded to whole VND.
 */
final class CartPricer
{
    /**
     * @param MenuItem[] $products live menu
     * @return array<int, MenuItem> keyed by product id
     */
    public static function catalog(array $products): array
    {
        $byId = [];
        foreach ($products as $p) {
            $byId[$p->id] = $p;
        }
        return $byId;
    }

    /**
     * @param CartLine[]          $lines
     * @param array<int,MenuItem> $catalog
     * @throws \InvalidArgumentException unknown_product:<id> | unknown_modifier:<id> | unknown_addon:<id>
     */
    public function price(array $lines, array $catalog): PricedCart
    {
        $priced = [];
        foreach ($lines as $l) {
            $item = $catalog[$l->productId] ?? null;
            if ($item === null) {
                throw new \InvalidArgumentException('unknown_product:' . $l->productId);
            }

            $unit = $item->priceVnd;
            $name = $item->name;
            if ($l->modificatorId > 0) {
                $opt = self::findOption($item, $l->modificatorId);
                if ($opt === null) {
                    throw new \InvalidArgumentException('unknown_modifier:' . $l->modificatorId);
                }
                $unit = (int)$opt['price'];
                $name .= ' (' . $opt['name'] . ')';
            } elseif ($item->modifierGroups !== [] && $unit <= 0) {
                // A dish priced only through its variants: without one it
                // would reach Poster for 0 ₫.
                throw new \InvalidArgumentException('unknown_modifier:0');
            }

            $addons = 0;
            foreach ($l->modifications as $m) {
                $addon = self::findAddon($item, (int)$m['id']);
                if ($addon === null) {
                    throw new \InvalidArgumentException('unknown_addon:' . $m['id']);
                }
                $addons += (int)round(((int)$addon['price']) * (float)$m['count']);
                $name   .= ' +' . $addon['name'];
            }

            $priced[] = new PricedLine(
                line:    $l,
                item:    $item,
                unitVnd: $unit + $addons,
                sumVnd:  (int)round(($unit + $addons) * $l->count),
                label:   $name,
            );
        }
        return new PricedCart($priced);
    }

    /** @return ?array{id:int,name:string,price:int} */
    private static function findOption(MenuItem $item, int $optionId): ?array
    {
        foreach ($item->toJson()['modifier_groups'] as $g) {
            foreach ($g['options'] as $o) {
                if ((int)$o['id'] === $optionId) return $o;
            }
        }
        return null;
    }

    /** @return ?array{id:int,name:string,price:int} */
    private static function findAddon(MenuItem $item, int $addonId): ?array
    {
        foreach ($item->toJson()['modifications'] as $m) {
            if ((int)$m['id'] === $addonId) return $m;
        }
        return null;
    }
}
