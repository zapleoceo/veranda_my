<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\LinkExpanderInterface;
use App\Delivery\Domain\Located;
use App\Delivery\Domain\MapsLink;
use App\Delivery\Domain\OrderAppError;
use App\OnlineOrder\Contracts\GeocoderInterface;
use App\OnlineOrder\Domain\DeliveryAddress;
use App\OnlineOrder\Domain\GeoPoint;

/**
 * Turns «where to bring it» into a map point with a readable address:
 * the guest's current location (Telegram / phone GPS) or a Google Maps
 * link they pasted. The point is what the courier and the delivery fee
 * use; the address text is only what people read.
 */
final class LocationService
{
    public function __construct(
        private readonly GeocoderInterface     $geocoder,
        private readonly LinkExpanderInterface $links,
    ) {}

    public function fromCoordinates(float $lat, float $lng): Located
    {
        if (!GeoPoint::valid($lat, $lng) || ($lat == 0.0 && $lng == 0.0)) throw new OrderAppError('location_invalid');
        return new Located($this->named(round($lat, 6), round($lng, 6)), true);
    }

    public function fromLink(string $text): Located
    {
        $url = MapsLink::extract($text);
        if ($url === null || !MapsLink::isMapsLink($url)) throw new OrderAppError('link_unrecognized');

        if (MapsLink::isShort($url)) {
            $url = $this->links->expand($url) ?? throw new OrderAppError('link_unrecognized');
        }
        $c = MapsLink::coordinates($url);
        // Map centre only (@lat,lng without a pin): approximate, the guest adds the house.
        if ($c !== null) return new Located($this->named($c[0], $c[1]), MapsLink::pinned($url));

        // Shared places («Veranda - bar, Trần Khát Chân, Nha Trang») carry no
        // numbers: geocode the name, then the street part without the business.
        $name = MapsLink::placeName($url);
        foreach ($name === null ? [] : self::queries($name) as $q) {
            $p = $this->safe(fn() => $this->geocoder->geocode($q));
            if ($p !== null) return new Located(new GeoPoint($p->lat, $p->lng, $name), false);
        }
        throw new OrderAppError('link_unrecognized');
    }

    /**
     * An address typed as a Google Maps link («https://maps.app.goo.gl/…»,
     * saved like that by the old checkout or pasted where the keyboard
     * didn't fire «paste») becomes a pin plus a readable street; the link
     * stays in the courier note. Anything else passes through untouched.
     */
    public function enrich(DeliveryAddress $a): DeliveryAddress
    {
        if ($a->point !== null) return $a;
        $link = MapsLink::extract($a->text);
        if ($link === null || !MapsLink::isMapsLink($link)) return $a;
        try {
            $found = $this->fromLink($link);
        } catch (\Throwable) {
            return $a;
        }
        $rest = trim(str_replace($link, '', $a->text), " ,;\n\t");
        $text = trim(($rest !== '' ? $rest . ', ' : '') . (string)$found->point->address, ', ');
        $note = trim($a->note . ($a->note !== '' ? ' · ' : '') . $link);
        return new DeliveryAddress($text, $found->point, $a->apartment, $note);
    }

    /**
     * Geocoder queries for a shared place, most specific first. OpenStreetMap
     * rarely knows the business and chokes on long Vietnamese admin chains,
     * so also try «street, city» and «business, city». At most 4 lookups.
     *
     * @return list<string>
     */
    public static function queries(string $name): array
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', $name)), fn($p) => $p !== ''));
        $n = count($parts);
        $q = [$name];
        if ($n >= 2) $q[] = implode(', ', array_slice($parts, 1));
        if ($n >= 3) {
            $city = $parts[$n - 2];
            $q[] = $parts[1] . ', ' . $city;
            $q[] = $parts[0] . ', ' . $city;
        }
        return array_slice(array_values(array_unique($q)), 0, 4);
    }

    private function named(float $lat, float $lng): GeoPoint
    {
        $p = new GeoPoint($lat, $lng);
        $address = $this->safe(fn() => $this->geocoder->reverse($p));
        return new GeoPoint($lat, $lng, $address ?: sprintf('%.6f, %.6f', $lat, $lng));
    }

    private function safe(callable $fn): mixed
    {
        try { return $fn(); } catch (\Throwable) { return null; }
    }
}
