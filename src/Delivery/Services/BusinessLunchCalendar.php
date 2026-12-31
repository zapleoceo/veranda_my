<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use DateTimeImmutable;
use DateTimeZone;

final class BusinessLunchCalendar
{
    public const DISHES = [1 => 671, 2 => 672, 3 => 676, 4 => 664, 5 => 667];

    public static function serving(int $timestamp, ?int $serviceAt = null): bool
    {
        $hour = (int) self::local($timestamp)->format('G');
        return $hour >= OrderIntake::OPEN_HOUR && $hour < 15
            && ($serviceAt === null || (self::sameDay($timestamp, $serviceAt) && self::serving($serviceAt)));
    }

    public static function dishAt(int $timestamp): ?int
    {
        if (!self::serving($timestamp)) return null;
        return self::DISHES[(int) self::local($timestamp)->format('N')] ?? null;
    }

    /** @return list<int> */
    public static function unavailableAt(int $timestamp): array
    {
        return array_values(array_diff(self::DISHES, [self::dishAt($timestamp)]));
    }

    public static function nextStart(int $dishId, int $timestamp): int
    {
        $weekday = array_search($dishId, self::DISHES, true);
        if ($weekday === false) {
            throw new \InvalidArgumentException('Блюдо отсутствует в расписании бизнес-ланча.');
        }
        $day = self::local($timestamp);
        $days = ($weekday - (int) $day->format('N') + 7) % 7;
        $start = $day->setTime(OrderIntake::OPEN_HOUR, 0)->modify("+{$days} days");
        return ($start > $day ? $start : $start->modify('+7 days'))->getTimestamp();
    }

    public static function sameDay(int $a, int $b): bool
    {
        return self::local($a)->format('Y-m-d') === self::local($b)->format('Y-m-d');
    }

    private static function local(int $timestamp): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone(DishStopService::TIME_ZONE));
    }
}
