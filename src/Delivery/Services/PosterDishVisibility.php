<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\DishVisibilityInterface;
use App\Payday3\Contracts\PosterApiProviderInterface;

/**
 * Hides / shows a tech card on the register of one venue.
 *
 * menu.updateDish with only dish_id + visible[spot] changes the venue's
 * visibility and leaves the rest of the card alone — checked on the live
 * account (2026-12-06) on a throw-away dish with an ingredient and a
 * modifier group: name, price, category, workshop, recipe and modifiers
 * were identical after every toggle. Simple products (type 3) need
 * menu.updateProduct, which rewrites the whole card, so they are refused.
 */
final class PosterDishVisibility implements DishVisibilityInterface
{
    public function __construct(
        private readonly PosterApiProviderInterface $poster,
        private readonly int $spotId,
    ) {}

    public function state(int $productId): array
    {
        $p = $this->poster->client()->request('menu.getProduct', ['product_id' => $productId]);
        if (!is_array($p) || (int)($p['product_id'] ?? 0) !== $productId) {
            throw new \RuntimeException('Poster не нашёл блюдо #' . $productId);
        }
        $visible = null;
        foreach ((array)($p['spots'] ?? []) as $s) {
            if (is_array($s) && (int)($s['spot_id'] ?? 0) === $this->spotId) $visible = (string)($s['visible'] ?? '1') === '1';
        }
        return [
            'dish'    => (string)($p['type'] ?? '') === '2' && (string)($p['different_spots_prices'] ?? '0') === '1' && $visible !== null,
            'visible' => (bool)$visible && (string)($p['hidden'] ?? '0') !== '1',
            'globally_hidden' => (string)($p['hidden'] ?? '0') === '1',
        ];
    }

    public function setVisible(int $productId, bool $visible): void
    {
        $this->poster->client()->request('menu.updateDish', [
            'dish_id' => $productId,
            'visible' => [$this->spotId => $visible ? 1 : 0],
        ], 'POST');
        if ($this->state($productId)['visible'] !== $visible) {
            throw new \RuntimeException('Poster не применил ' . ($visible ? 'возврат' : 'стоп') . ' для блюда #' . $productId);
        }
    }
}
