<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\KitchenStatsInterface;
use App\Delivery\Contracts\SiteMenuLayoutInterface;
use App\Infrastructure\Logger;
use App\Order\Contracts\PosterMenuProviderInterface;
use App\Order\Domain\Category;
use App\Order\Domain\MenuItem;
use App\Order\Services\CartPricer;

/**
 * The guest menu: the live Poster menu (cached), enriched with what the
 * kitchen knows — typical cooking time and what guests order most.
 *
 * Kitchen tracking: a dish shows per-dish progress only when it has a
 * kitchen station in Poster AND a cooking history in kitchen_stats. A
 * station that never presses «Готово» (e.g. a bar without Kitchen Kit)
 * has no history, so its items count as ready when the order is accepted
 * instead of hanging in «cooking» forever.
 */
final class GuestMenuService
{
    private ?array $prepCache = null;

    /**
     * @param PosterMenuProviderInterface      $menu what guests browse (may be cached)
     * @param PosterMenuProviderInterface|null $live uncached Poster menu for checkout pricing
     */
    public function __construct(
        private readonly PosterMenuProviderInterface  $menu,
        private readonly KitchenStatsInterface        $stats,
        private readonly int                          $defaultPrepMin,
        private readonly ?PosterMenuProviderInterface $live = null,
        private readonly ?SiteMenuLayoutInterface     $site = null,
    ) {}

    /** @return array<int, MenuItem> sellable products keyed by id (browsing copy) */
    public function catalog(): array
    {
        return self::sellable($this->menu->fetchActiveProducts());
    }

    /**
     * The menu exactly as Poster has it right now — what checkout prices
     * against, so the QR amount always equals what Poster will charge.
     *
     * @return array<int, MenuItem>
     */
    public function liveCatalog(): array
    {
        return self::sellable(($this->live ?? $this->menu)->fetchActiveProducts());
    }

    /** @param MenuItem[] $items */
    private static function sellable(array $items): array
    {
        return CartPricer::catalog(array_filter(
            $items,
            static fn(MenuItem $p) => $p->name !== '' && ($p->priceVnd > 0 || $p->modifierGroups),
        ));
    }

    /** @return array{0:int,1:bool} [typical prep minutes, tracked in Kitchen Kit] */
    public function prepFor(MenuItem $item): array
    {
        if ($item->workshopId <= 0) return [0, false];
        $prep = $this->prepMinutes()[$item->id] ?? null;
        return $prep !== null ? [max(1, $prep), true] : [$this->defaultPrepMin, false];
    }

    public function view(): array
    {
        $layout = $this->site === null ? [] : $this->safe(fn() => $this->site->layout(), []);
        return $layout ? $this->siteView($layout) : $this->posterView();
    }

    /**
     * The menu exactly as the site shows it: its sections (Кухня, Бар), its
     * categories and names in every language, only dishes published there,
     * in its order. Prices and options still come from Poster.
     */
    private function siteView(array $layout): array
    {
        $catalog = $this->catalog();
        $products = [];
        $categories = [];
        $taken = [];
        foreach ($layout as $cat) {
            $n = 0;
            foreach ($cat['poster_ids'] as $pid) {
                if (isset($taken[$pid]) || !isset($catalog[$pid])) continue;
                $taken[$pid] = true;
                [$prep, $tracked] = $this->prepFor($catalog[$pid]);
                $j = $catalog[$pid]->toJson();
                unset($j['hidden'], $j['sort']);
                $j['category_id'] = $cat['category_id'];
                $j['prep_min'] = $prep;
                $j['tracked']  = $tracked;
                $products[] = $j;
                $n++;
            }
            if ($n === 0) continue;
            $categories[] = [
                'id'         => $cat['category_id'],
                'name'       => $cat['category']['ru'],
                'names'      => $cat['category'],
                'section_id' => $cat['section_id'],
                'section'    => $cat['section'],
            ];
        }
        return ['categories' => $categories, 'products' => $products, 'popular' => []];
    }

    /** Fallback when the site layout can't be read: raw Poster categories. */
    private function posterView(): array
    {
        $catalog = $this->catalog();

        $usedCats = [];
        $products = [];
        foreach ($catalog as $item) {
            [$prep, $tracked] = $this->prepFor($item);
            $j = $item->toJson();
            unset($j['hidden'], $j['sort']);
            $j['prep_min'] = $prep;
            $j['tracked']  = $tracked;
            $products[] = $j;
            $usedCats[$item->categoryId] = true;
        }

        $categories = [];
        foreach ($this->menu->fetchCategories() as $c) {
            /** @var Category $c */
            if (isset($usedCats[$c->id])) $categories[] = $c->toJson();
        }

        // «Popular»: what the kitchen cooks most, only dishes with a photo.
        $popular = [];
        foreach ($this->safe(fn() => $this->stats->popularDishes(40), []) as $id) {
            if (isset($catalog[$id]) && $catalog[$id]->photoUrl !== '') $popular[] = $id;
            if (count($popular) >= 8) break;
        }

        return ['categories' => $categories, 'products' => $products, 'popular' => $popular];
    }

    /** @return array<int,int> */
    private function prepMinutes(): array
    {
        return $this->prepCache ??= $this->safe(fn() => $this->stats->prepMinutes(), []);
    }

    private function safe(callable $fn, mixed $fallback): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            try { Logger::get()->warning('[tma/menu] kitchen stats unavailable', ['err' => $e->getMessage()]); }
            catch (\Throwable) {}
            return $fallback;
        }
    }
}
