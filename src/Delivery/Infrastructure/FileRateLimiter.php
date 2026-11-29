<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

/**
 * Sliding-window limiter on small files in a private directory — enough
 * for low-traffic endpoints that cost money (delivery quotes geocode
 * through Google). No sessions: Mini App requests are stateless.
 */
final class FileRateLimiter
{
    public function __construct(private readonly string $dir) {}

    /** Records the hit and says whether it is within $max per $windowSec. */
    public function hit(string $key, int $max, int $windowSec, ?int $now = null): bool
    {
        $now ??= time();
        $file = rtrim($this->dir, '/\\') . '/rl_' . hash('sha256', $key) . '.json';
        $fh = @fopen($file, 'c+');
        if ($fh === false) return true; // never block guests because of disk trouble
        try {
            flock($fh, LOCK_EX);
            $hits = json_decode((string)stream_get_contents($fh), true);
            $hits = array_values(array_filter(is_array($hits) ? $hits : [], static fn($t) => is_int($t) && $t > $now - $windowSec));
            $ok = count($hits) < $max;
            if ($ok) $hits[] = $now;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($hits));
            return $ok;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
