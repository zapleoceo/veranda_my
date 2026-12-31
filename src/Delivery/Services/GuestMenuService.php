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
        private readonly ?DishStopService $dishStops = null,
    ) {}

    /** @return array<int, MenuItem> sellable products keyed by id (browsing copy) */
    public function catalog(): array
    {
        return self::sellable($this->menu->fetchActiveProducts());
    }

    /**
     * Uncached Poster prices, with the current channel's stops and lunch publication.
     *
     * @return array<int, MenuItem>
     */
    public function liveCatalog(bool $courier = false, ?int $timestamp = null, ?int $serviceAt = null): array
    {
        $catalog = self::sellable(($this->live ?? $this->menu)->fetchActiveProducts());
        $stopped = $this->dishStops?->active($timestamp, $serviceAt)[$courier ? 'delivery' : 'all'];
        foreach ($stopped ?? [] as $id) unset($catalog[$id]);
        return $this->filterCheckoutLunch($catalog, $courier, $timestamp, $serviceAt, $stopped);
    }

    /** Also used by the public delivery checkout, which keeps its own pricing catalog. */
    public function filterCheckoutLunch(
        array $catalog, bool $courier, ?int $timestamp = null, ?int $serviceAt = null, ?array $stopped = null,
    ): array {
        if (!BusinessLunchMenu::enabled()) return $catalog;
        $catalog = BusinessLunchMenu::filterBreakfast($catalog, $timestamp, $serviceAt);
        if (!array_intersect_key(
            $catalog, array_fill_keys(BusinessLunchCalendar::DISHES, true),
        )) {
            return $catalog;
        }
        $stopped ??= $this->dishStops?->active($timestamp, $serviceAt)[$courier ? 'delivery' : 'all'];
        $layout = $this->site === null ? [] : $this->safe(fn() => $this->site->layout(), []);
        return BusinessLunchMenu::filterCheckout($catalog, $layout, $stopped);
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
        // Own history first; a dish with too few tickets takes its
        // category's typical time, then its station's — so the seven
        // kombuchas don't show 1, 3, 4 and 15 minutes. Shown in 5-minute
        // steps: a guest reads «~5 min», not a kitchen median.
        $prep = $this->prepMinutes()[$item->id]
            ?? $this->groupPrep()['c'][$item->categoryId]
            ?? $this->groupPrep()['w'][$item->workshopId]
            ?? null;
        return $prep !== null ? [self::bucket($prep), true] : [self::bucket($this->defaultPrepMin), false];
    }

    /** 1–7 → 5, 8–12 → 10, 13–17 → 15 … */
    public static function bucket(int $min): int
    {
        return $min <= 7 ? 5 : (int)(round($min / 5) * 5);
    }

    private ?array $groupCache = null;

    /** @return array{c: array<int,int>, w: array<int,int>} median prep by Poster category and by station */
    private function groupPrep(): array
    {
        if ($this->groupCache !== null) return $this->groupCache;
        $byCat = []; $byWs = [];
        $known = $this->prepMinutes();
        foreach ($this->safe(fn() => $this->catalog(), []) as $item) {
            if (!isset($known[$item->id]) || $item->workshopId <= 0) continue;
            $byCat[$item->categoryId][] = $known[$item->id];
            $byWs[$item->workshopId][] = $known[$item->id];
        }
        $median = static function (array $v): int { sort($v); $n = count($v); return $n % 2 ? $v[intdiv($n, 2)] : (int)round(($v[$n / 2 - 1] + $v[$n / 2]) / 2); };
        return $this->groupCache = ['c' => array_map($median, $byCat), 'w' => array_map($median, $byWs)];
    }

    public function view(): array
    {
        $layout = $this->site === null ? [] : $this->safe(fn() => $this->site->layout(), []);
        $stops = $this->dishStops?->active();
        $lunchEnabled = BusinessLunchMenu::enabled();
        $hiddenLunch = $lunchEnabled ? array_fill_keys($stops['all'] ?? BusinessLunchCalendar::DISHES, true) : null;
        $view = $layout ? $this->siteView($layout, $hiddenLunch) : $this->posterView($lunchEnabled);
        if ($stops !== null) {
            // The browsing menu is cached for minutes; stops apply at once.
            // delivery — off the courier menu; stop_ids — not cooked at all (pickup too).
            $view['delivery_stop_ids'] = $stops['delivery'];
            $view['stop_ids'] = $stops['all'];
        }
        return $view;
    }

    /**
     * The menu exactly as the site shows it: its sections (Кухня, Бар), its
     * categories and names in every language, only dishes published there,
     * in its order. Prices and options still come from Poster.
     */
    private function siteView(array $layout, ?array $hiddenLunch): array
    {
        $catalog = $this->catalog();
        if ($hiddenLunch !== null) $catalog = BusinessLunchMenu::filterBreakfast($catalog);
        $products = [];
        $categories = [];
        $taken = [];
        foreach ($layout as $cat) {
            $n = 0;
            foreach ($cat['poster_ids'] as $pid) {
                if (isset($taken[$pid]) || !isset($catalog[$pid])) continue;
                if (!BusinessLunchMenu::visible($pid, (string)$cat['category']['ru'], $hiddenLunch)) continue;
                $taken[$pid] = true;
                [$prep, $tracked] = $this->prepFor($catalog[$pid]);
                $j = $catalog[$pid]->toJson();
                unset($j['hidden'], $j['sort']);
                $j['category_id'] = $cat['category_id'];
                // The site's own names (ru/en/vi): «Комбуча манго», not a bare «Комбуча».
                if (isset($cat['titles'][$pid])) $j['names'] = $cat['titles'][$pid];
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
    private function posterView(bool $lunchEnabled): array
    {
        $catalog = $this->catalog();
        if ($lunchEnabled) {
            $catalog = BusinessLunchMenu::filterBreakfast($catalog);
            // Without the site's published category we cannot offer a lunch.
            foreach (BusinessLunchCalendar::DISHES as $id) unset($catalog[$id]);
        }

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
