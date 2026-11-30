<?php

declare(strict_types=1);

namespace App\Delivery\Repositories;

use App\Delivery\Contracts\KitchenStatsInterface;
use App\Infrastructure\Config;
use App\Infrastructure\Database;

/**
 * Typical cooking time per dish and current kitchen load, from our own
 * kitchen_stats (filled from Poster Kitchen Kit every 5 minutes).
 *
 * Prep time = median of (ready_pressed_at − ticket_sent_at) over the last
 * 30 days, ignoring obvious noise (under 1 or over 90 minutes). The median
 * is cached in a file for an hour: it moves slowly and the query scans a
 * month of rows.
 */
final class MysqlKitchenStats implements KitchenStatsInterface
{
    private const CACHE_TTL = 3600;
    private const MIN_SAMPLES = 3;

    public function __construct(private readonly Database $db) {}

    public function prepMinutes(): array
    {
        // v2: fast tickets are counted (the old cache had them dropped).
        $file = Config::privateDir('cache') . '/tma_prep_minutes_v2.json';
        if (is_file($file) && filemtime($file) > time() - self::CACHE_TTL) {
            $cached = json_decode((string)@file_get_contents($file), true);
            if (is_array($cached)) return array_map('intval', $cached);
        }

        $rows = $this->db->query(
            "SELECT dish_id, TIMESTAMPDIFF(SECOND, ticket_sent_at, ready_pressed_at) AS sec
               FROM {$this->db->t('kitchen_stats')}
              WHERE ticket_sent_at >= ? AND ready_pressed_at IS NOT NULL AND was_deleted = 0
                AND ready_pressed_at > ticket_sent_at",
            [date('Y-m-d H:i:s', time() - 30 * 86400)]
        )->fetchAll();

        $byDish = [];
        foreach ($rows as $r) {
            $sec = (int)$r['sec'];
            // Drinks are often «ready» within seconds: those tickets are the
            // typical case, not noise. Dropping everything under a minute
            // (as before) left only the rare slow kombucha and made it «15 min».
            // Over 90 min is a ticket nobody closed.
            if ($sec <= 0 || $sec > 90 * 60) continue;
            $byDish[(int)$r['dish_id']][] = $sec;
        }
        $out = [];
        foreach ($byDish as $dish => $secs) {
            if (count($secs) < self::MIN_SAMPLES) continue;
            $out[$dish] = max(1, (int)round(self::median($secs) / 60));
        }

        @file_put_contents($file, json_encode($out), LOCK_EX);
        return $out;
    }

    public function dishesCooking(): int
    {
        $row = $this->db->query(
            "SELECT COUNT(*) AS n FROM {$this->db->t('kitchen_stats')}
              WHERE ticket_sent_at >= ? AND ready_pressed_at IS NULL AND was_deleted = 0
                AND transaction_closed_at IS NULL",
            [date('Y-m-d H:i:s', time() - 2 * 3600)]
        )->fetch();
        return (int)($row['n'] ?? 0);
    }

    public function popularDishes(int $limit): array
    {
        $file = Config::privateDir('cache') . '/tma_popular.json';
        if (is_file($file) && filemtime($file) > time() - self::CACHE_TTL) {
            $cached = json_decode((string)@file_get_contents($file), true);
            if (is_array($cached)) return array_slice(array_map('intval', $cached), 0, $limit);
        }
        $rows = $this->db->query(
            "SELECT dish_id, COUNT(*) AS n FROM {$this->db->t('kitchen_stats')}
              WHERE ticket_sent_at >= ? AND was_deleted = 0
              GROUP BY dish_id ORDER BY n DESC LIMIT 40",
            [date('Y-m-d H:i:s', time() - 30 * 86400)]
        )->fetchAll();
        $ids = array_map(static fn(array $r) => (int)$r['dish_id'], $rows);
        @file_put_contents($file, json_encode($ids), LOCK_EX);
        return array_slice($ids, 0, $limit);
    }

    /** @param int[] $values non-empty */
    public static function median(array $values): float
    {
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);
        return $n % 2 ? (float)$values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }
}
