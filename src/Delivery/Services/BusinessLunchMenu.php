<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Infrastructure\Config;

final class BusinessLunchMenu
{
    // Menu translation tables store Vietnamese as vn.
    public const LABELS = ['ru' => 'Бизнес-ланч', 'en' => 'Business lunch', 'vn' => 'Cơm trưa văn phòng'];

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
}
