<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Infrastructure\Config;

final class BusinessLunchMenu
{
    // Menu translation tables store Vietnamese as vn.
    public const BREAKFAST_CATEGORY = 14; // Poster, not the local menu ID
    public const LABELS = ['ru' => 'Бизнес-ланч', 'en' => 'Business lunch', 'vn' => 'Cơm trưa văn phòng'];

    public static function filterBreakfast(array $catalog, ?int $now = null, ?int $serviceAt = null): array
    {
        if (BusinessLunchCalendar::serving($now ?? time(), $serviceAt)) return $catalog;
        return array_filter($catalog, static fn($item) => $item->categoryId !== self::BREAKFAST_CATEGORY);
    }

    public static function enabled(): bool
    {
        return Config::bool('BUSINESS_LUNCH_SCHEDULE');
    }

    public static function isLunch(int $posterId): bool
    {
        return in_array($posterId, BusinessLunchCalendar::DISHES, true);
    }

    /** @param array<int, true>|null $hidden Null leaves the legacy menu intact. */
    public static function visible(int $posterId, string $categoryRu, ?array $hidden): bool
    {
        return $hidden === null || !self::isLunch($posterId)
            || ($categoryRu === self::LABELS['ru'] && !isset($hidden[$posterId]));
    }

    /** Keep ordinary products and only lunches confirmed available in the published category. */
    public static function filterCheckout(array $catalog, array $layout, ?array $stopped): array
    {
        $allowed = [];
        if ($stopped !== null) {
            $hidden = array_fill_keys($stopped, true);
            foreach ($layout as $category) {
                if ($category['category']['ru'] !== self::LABELS['ru']) continue;
                foreach ($category['poster_ids'] as $id) {
                    if (self::visible($id, self::LABELS['ru'], $hidden)) $allowed[$id] = true;
                }
            }
        }
        foreach (BusinessLunchCalendar::DISHES as $id) {
            if (!isset($allowed[$id])) unset($catalog[$id]);
        }
        return $catalog;
    }
}
