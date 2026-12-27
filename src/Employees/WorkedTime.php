<?php

declare(strict_types=1);

namespace App\Employees;

final class WorkedTime
{
    /** @param array<string, mixed> $row */
    public static function minutesFromRow(array $row): int
    {
        $worked = $row['worked_time'] ?? $row['workedTime'] ?? null;
        return is_numeric($worked) ? (int) round((float) $worked) : 0;
    }

    /** @param array<string, mixed> $row */
    public static function hoursFromRow(array $row): float
    {
        $minutes = self::minutesFromRow($row);
        return $minutes > 0 ? round($minutes / 60, 2) : 0.0;
    }
}
