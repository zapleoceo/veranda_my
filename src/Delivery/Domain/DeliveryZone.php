<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

use App\OnlineOrder\Domain\GeoPoint;

/**
 * The area Veranda delivers to: a polygon of [lat, lng] vertices drawn by
 * the owner. A point is inside by the even-odd (ray casting) rule — fine at
 * city scale, where lat/lng behave like flat coordinates.
 */
final class DeliveryZone
{
    /** @param list<array{0:float,1:float}> $vertices */
    private function __construct(public readonly array $vertices) {}

    /** @param mixed $raw list of [lat, lng] (or {lat, lng}); null when it isn't a polygon */
    public static function fromArray(mixed $raw): ?self
    {
        if (!is_array($raw)) return null;
        $v = [];
        foreach ($raw as $p) {
            $lat = is_array($p) ? ($p['lat'] ?? $p[0] ?? null) : null;
            $lng = is_array($p) ? ($p['lng'] ?? $p[1] ?? null) : null;
            if (!is_numeric($lat) || !is_numeric($lng)) return null;
            $lat = (float)$lat; $lng = (float)$lng;
            if (abs($lat) > 90 || abs($lng) > 180) return null;
            $v[] = [round($lat, 6), round($lng, 6)];
        }
        return count($v) >= 3 && count($v) <= 500 ? new self($v) : null;
    }

    public function contains(GeoPoint $p): bool
    {
        $in = false;
        $n = count($this->vertices);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$yi, $xi] = $this->vertices[$i];
            [$yj, $xj] = $this->vertices[$j];
            if ((($yi > $p->lat) !== ($yj > $p->lat))
                && ($p->lng < ($xj - $xi) * ($p->lat - $yi) / ($yj - $yi) + $xi)) {
                $in = !$in;
            }
        }
        return $in;
    }

    /** @return list<array{0:float,1:float}> */
    public function toArray(): array { return $this->vertices; }
}
