<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Infrastructure\Config;
use App\Payday3\Contracts\PosterApiProviderInterface;

/**
 * Is a cash shift open in Poster right now? (finance.getCashShifts: an open
 * shift has no close time.) Asked at most every 5 minutes; the answer is
 * cached in a file shared by the cron and the web.
 */
class PosterCashShift
{
    private const TTL = 300;

    public function __construct(private readonly PosterApiProviderInterface $poster) {}

    /** @return array{open:bool, since:?string} null when Poster can't be asked */
    public function current(bool $fresh = false): ?array
    {
        $file = Config::privateDir('cache') . '/tma_cash_shift.json';
        if (!$fresh && is_file($file) && filemtime($file) > time() - self::TTL) {
            $c = json_decode((string)@file_get_contents($file), true);
            if (is_array($c) && isset($c['open'])) return ['open' => (bool)$c['open'], 'since' => $c['since'] ?? null];
        }
        try {
            $rows = $this->poster->client()->request('finance.getCashShifts', [
                'dateFrom' => date('Ymd', time() - 2 * 86400),
                'dateTo'   => date('Ymd'),
                'timezone' => 'client',
            ], 'GET');
        } catch (\Throwable) {
            // Poster down: keep the last known answer and ask again in a
            // minute, instead of every request waiting on a dead API.
            $c = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
            if (!is_array($c) || !isset($c['open'])) return null;
            @touch($file, time() - self::TTL + 60);
            return ['open' => (bool)$c['open'], 'since' => $c['since'] ?? null];
        }
        $out = self::fromRows(is_array($rows) ? $rows : []);
        @file_put_contents($file, json_encode($out), LOCK_EX);
        return $out;
    }

    /** @internal public for tests */
    public static function fromRows(array $rows): array
    {
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $end = trim((string)($r['date_end'] ?? ''));
            $closed = ((int)($r['timeend'] ?? 0)) > 0 || ($end !== '' && !str_starts_with($end, '0000'));
            if (!$closed) return ['open' => true, 'since' => (string)($r['date_start'] ?? '') ?: null];
        }
        return ['open' => false, 'since' => null];
    }
}
