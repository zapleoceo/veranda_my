<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

use App\Delivery\Domain\DeliveryZone;
use App\Infrastructure\Database;
use App\OnlineOrder\Contracts\DeliveryAreaInterface;
use App\OnlineOrder\Domain\DeliveryQuote;
use App\OnlineOrder\Domain\GeoPoint;

/**
 * Delivery and payment rules of the Mini App, set by the owner in
 * /admin/payments («Онлайн-заказы») and kept in system_meta:
 *
 *   - delivery costs FEE; from FREE_FROM (food, after discount) it's free;
 *   - cash on delivery / at the till only below CASH_MAX (food + delivery);
 *     from it the order is prepaid in full (QR or deposit);
 *   - only inside the drawn zone.
 *
 * The defaults are the owner's rules of 2026-12-01; the zone is traced from
 * the map they marked (accuracy ~150 m, refine it in the admin).
 */
final class DeliveryRules implements DeliveryAreaInterface
{
    public const DEFAULT_FEE       = 20000;
    public const DEFAULT_FREE_FROM = 200000;
    public const DEFAULT_CASH_MAX  = 500000;
    /** Restaurant (estimated from the map; ETA only). */
    public const DEFAULT_RESTAURANT = [12.2978304, 109.2191066]; // Google Maps «Veranda - restaurant & bar»
    public const DEFAULT_ZONE = [
        [12.299029, 109.201389], [12.300098, 109.204463], [12.299486, 109.209466], [12.299687, 109.215356],
        [12.299341, 109.21934], [12.298293, 109.222178], [12.2961, 109.219733], [12.292932, 109.215188],
        [12.290124, 109.2106], [12.288583, 109.20783], [12.286099, 109.205666], [12.282895, 109.20359],
        [12.279673, 109.202749], [12.275935, 109.202709], [12.273055, 109.203058], [12.271733, 109.204943],
        [12.271474, 109.207931], [12.270375, 109.209296], [12.268078, 109.209082], [12.266699, 109.207524],
        [12.265065, 109.203779], [12.263524, 109.201009], [12.261674, 109.199754], [12.260939, 109.195901],
        [12.261386, 109.194861], [12.26454, 109.195464], [12.268328, 109.196977], [12.271208, 109.196628],
        [12.273678, 109.19485], [12.276235, 109.192076], [12.278655, 109.188826], [12.280783, 109.185857],
        [12.281435, 109.185532], [12.282976, 109.188302], [12.284631, 109.19303], [12.285891, 109.197806],
        [12.285178, 109.199864], [12.287036, 109.203089], [12.288756, 109.205837], [12.29191, 109.206441],
        [12.295598, 109.205008], [12.298017, 109.201758],
    ];

    private const K_FEE   = 'tma_delivery_fee_vnd';
    private const K_FREE  = 'tma_delivery_free_from_vnd';
    private const K_CASHM = 'tma_cash_max_vnd';
    private const K_CASH  = 'tma_cash_enabled';
    private const K_ZONE  = 'tma_delivery_zone';
    private const K_REST  = 'tma_restaurant_point';
    private const KEYS = [self::K_FEE, self::K_FREE, self::K_CASHM, self::K_CASH, self::K_ZONE, self::K_REST];

    private ?array $row = null;

    /** @param Database|\Closure():Database|null $db null = defaults only (tests) */
    public function __construct(private readonly Database|\Closure|null $db = null) {}

    public function feeVnd(): int       { return $this->int(self::K_FEE, self::DEFAULT_FEE); }
    public function freeFromVnd(): int  { return $this->int(self::K_FREE, self::DEFAULT_FREE_FROM); }
    public function cashMaxVnd(): int   { return $this->int(self::K_CASHM, self::DEFAULT_CASH_MAX); }
    public function cashEnabled(): bool { return ($this->load()[self::K_CASH] ?? '1') === '1'; }

    /** Delivery price for this much food (after discount): free from the threshold. */
    public function feeFor(int $foodVnd): int
    {
        $free = $this->freeFromVnd();
        return $free > 0 && $foodVnd >= $free ? 0 : $this->feeVnd();
    }

    /** Cash is for orders below the limit; from it the order is prepaid in full. */
    public function cashAllowedFor(int $payableVnd): bool
    {
        $max = $this->cashMaxVnd();
        return $this->cashEnabled() && ($max <= 0 || $payableVnd < $max);
    }

    public function zone(): DeliveryZone
    {
        $raw = $this->load()[self::K_ZONE] ?? '';
        return ($raw !== '' ? DeliveryZone::fromArray(json_decode($raw, true)) : null)
            ?? DeliveryZone::fromArray(self::DEFAULT_ZONE);
    }

    public function restaurant(): GeoPoint
    {
        $p = json_decode((string)($this->load()[self::K_REST] ?? ''), true);
        return is_array($p) && is_numeric($p[0] ?? null) && is_numeric($p[1] ?? null)
            ? new GeoPoint((float)$p[0], (float)$p[1])
            : new GeoPoint(self::DEFAULT_RESTAURANT[0], self::DEFAULT_RESTAURANT[1]);
    }

    public function contains(GeoPoint $point): bool { return $this->zone()->contains($point); }

    public function quote(GeoPoint $point): DeliveryQuote
    {
        $km = $this->restaurant()->distanceKm($point);
        // Scooter in town: ~3.2 min per km plus parking and the door.
        return DeliveryQuote::ok('zone', $this->feeVnd(), round($km, 2), (int)round($km * 3.2 + 4));
    }

    /** What the Mini App needs to show prices and the zone before any call. */
    public function frontend(): array
    {
        $r = $this->restaurant();
        return [
            'fee_vnd'       => $this->feeVnd(),
            'free_from_vnd' => $this->freeFromVnd(),
            'cash_max_vnd'  => $this->cashMaxVnd(),
            'zone'          => $this->zone()->toArray(),
            'restaurant'    => [$r->lat, $r->lng],
        ];
    }

    public function save(int $fee, int $freeFrom, int $cashMax, bool $cashEnabled, ?DeliveryZone $zone, ?GeoPoint $restaurant): void
    {
        $values = [
            self::K_FEE   => (string)max(0, $fee),
            self::K_FREE  => (string)max(0, $freeFrom),
            self::K_CASHM => (string)max(0, $cashMax),
            self::K_CASH  => $cashEnabled ? '1' : '0',
        ];
        if ($zone !== null) $values[self::K_ZONE] = json_encode($zone->toArray());
        if ($restaurant !== null) $values[self::K_REST] = json_encode([round($restaurant->lat, 6), round($restaurant->lng, 6)]);
        $db = $this->db();
        if ($db === null) { $this->row = $values + ($this->row ?? []); return; }
        $db->transaction(function () use ($db, $values): void {
            foreach ($values as $k => $v) {
                $db->query(
                    "INSERT INTO {$db->t('system_meta')} (meta_key, meta_value) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
                    [$k, $v]
                );
            }
        });
        $this->row = $values + ($this->row ?? []);
    }

    private function int(string $k, int $default): int
    {
        $v = $this->load()[$k] ?? '';
        return is_numeric($v) ? max(0, (int)$v) : $default;
    }

    private function db(): ?Database
    {
        return $this->db instanceof \Closure ? ($this->db)() : $this->db;
    }

    private function load(): array
    {
        if ($this->row !== null) return $this->row;
        $this->row = [];
        try {
            $db = $this->db();
            if ($db === null) return $this->row;
            $in = implode(',', array_fill(0, count(self::KEYS), '?'));
            foreach ($db->query("SELECT meta_key, meta_value FROM {$db->t('system_meta')} WHERE meta_key IN ($in)", self::KEYS)->fetchAll() as $r) {
                $this->row[(string)$r['meta_key']] = (string)$r['meta_value'];
            }
        } catch (\Throwable) {
            // no settings table yet: defaults
        }
        return $this->row;
    }
}
