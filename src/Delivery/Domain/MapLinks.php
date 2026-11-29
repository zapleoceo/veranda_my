<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * Ways to open one delivery point in a map app — for the guest, the
 * courier and staff alike, always from the same lat/lng pair (never a text
 * search, never a fresh geocode). HTTPS links are the dependable path in a
 * Telegram Mini App and in a chat message; `geo:` is an extra the Android
 * client may hand to the system app chooser. No name or phone goes along.
 */
final class MapLinks
{
    /** @return array{lat:float,lng:float,text:string,google:string,apple:string,geo:string,osm:string} */
    public static function for(float $lat, float $lng): array
    {
        $ll = self::fmt($lat) . ',' . self::fmt($lng);
        return [
            'lat'    => round($lat, 6),
            'lng'    => round($lng, 6),
            'text'   => self::fmt($lat) . ', ' . self::fmt($lng),
            'google' => 'https://www.google.com/maps/search/?api=1&query=' . $ll,
            'apple'  => 'https://maps.apple.com/?ll=' . $ll . '&q=' . $ll,
            'geo'    => 'geo:' . $ll . '?q=' . $ll,
            'osm'    => 'https://www.openstreetmap.org/?mlat=' . self::fmt($lat) . '&mlon=' . self::fmt($lng) . '#map=18/' . self::fmt($lat) . '/' . self::fmt($lng),
        ];
    }

    private static function fmt(float $v): string
    {
        return number_format(round($v, 6), 6, '.', '');
    }
}
