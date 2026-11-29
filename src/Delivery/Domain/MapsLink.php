<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * Reads a delivery point out of a Google Maps link a guest pasted
 * (share button, browser address bar, a pin someone sent them).
 *
 * Pure: no network. Short links (maps.app.goo.gl/…) are expanded by a
 * {@see \App\Delivery\Contracts\LinkExpanderInterface} first.
 */
final class MapsLink
{
    /** Hosts that only redirect to Google Maps. */
    private const SHORT_HOSTS = ['maps.app.goo.gl', 'goo.gl', 'g.co', 'share.google'];

    /** The first link in free text («Look: https://maps.app.goo.gl/x?g_st=ic»). */
    public static function extract(string $text): ?string
    {
        if (!preg_match('~https?://[^\s<>"\']+~i', $text, $m)) return null;
        return rtrim($m[0], '.,;)»”');
    }

    public static function host(string $url): string
    {
        return strtolower((string)parse_url($url, PHP_URL_HOST));
    }

    public static function isShort(string $url): bool
    {
        $h = self::host($url);
        if (!in_array($h, self::SHORT_HOSTS, true)) return false;
        // goo.gl and g.co are generic shorteners: only their maps links.
        return $h === 'maps.app.goo.gl' || $h === 'share.google'
            || str_starts_with((string)parse_url($url, PHP_URL_PATH), '/maps');
    }

    /** google.com, www.google.com.vn, maps.google.ru, consent.google.com … */
    public static function isGoogle(string $url): bool
    {
        return (bool)preg_match('~(^|\.)google\.(com|[a-z]{2,3})(\.[a-z]{2})?$~', self::host($url));
    }

    public static function isMapsLink(string $url): bool
    {
        return self::isShort($url) || self::isGoogle($url);
    }

    /**
     * Coordinates in a full Google Maps URL, most precise first:
     * the place marker (!3d…!4d…), an explicit query (q=, ll=, destination=),
     * a coordinate path (/search/12.2,109.1, /place/12°14'N…), and only
     * then the map viewport (@lat,lng,zoom).
     *
     * @return ?array{0: float, 1: float}
     */
    public static function coordinates(string $url): ?array
    {
        $f = self::find($url);
        return $f === null ? null : [$f[0], $f[1]];
    }

    /**
     * True when the link names a spot (a dropped pin, a place marker, an
     * explicit query); false when the only numbers are where the map was
     * centred (@lat,lng / center= / sll=) — that is not where anyone lives.
     */
    public static function pinned(string $url): bool
    {
        return (self::find($url)[2] ?? false) === true;
    }

    /** @return ?array{0: float, 1: float, 2: bool} lat, lng, is a real pin */
    private static function find(string $url): ?array
    {
        $url = self::unwrapConsent($url);
        $u = rawurldecode(str_replace('+', ' ', $url));
        $hit = static fn(?array $p, bool $pin) => $p === null ? null : [$p[0], $p[1], $pin];

        if (preg_match('~!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)~', $u, $m)) return $hit(self::pair($m[1], $m[2]), true);

        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        foreach (['q' => true, 'query' => true, 'll' => true, 'destination' => true, 'daddr' => true, 'center' => false, 'sll' => false] as $k => $pin) {
            if (is_string($q[$k] ?? null) && ($p = self::pairIn($q[$k])) !== null) return $hit($p, $pin);
        }

        $path = rawurldecode(str_replace('+', ' ', (string)parse_url($url, PHP_URL_PATH)));
        if (preg_match('~/(?:search|place|dir)/([^/@]+)~', $path, $m)) {
            if (($p = self::pairIn($m[1])) !== null) return $hit($p, true);
            if (($p = self::dms($m[1])) !== null) return $hit($p, true);
        }

        if (preg_match('~@(-?\d{1,2}\.\d+),(-?\d{1,3}\.\d+)~', $u, $m)) return $hit(self::pair($m[1], $m[2]), false);
        return null;
    }

    /** «Veranda Nha Trang» from /maps/place/Veranda+Nha+Trang/… — for geocoding when there are no numbers. */
    public static function placeName(string $url): ?string
    {
        $url = self::unwrapConsent($url);
        $path = (string)parse_url($url, PHP_URL_PATH);
        if (preg_match('~/place/([^/@]+)~', $path, $m)) {
            $name = trim(rawurldecode(str_replace('+', ' ', $m[1])));
            if ($name !== '' && self::pairIn($name) === null) return mb_substr($name, 0, 160);
        }
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $text = is_string($q['q'] ?? null) ? trim($q['q']) : (is_string($q['query'] ?? null) ? trim($q['query']) : '');
        return $text !== '' && self::pairIn($text) === null ? mb_substr($text, 0, 160) : null;
    }

    /** consent.google.com/?continue=<the real maps url> (EU cookie wall). */
    private static function unwrapConsent(string $url): string
    {
        if (self::host($url) !== 'consent.google.com') return $url;
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        return is_string($q['continue'] ?? null) ? $q['continue'] : $url;
    }

    /** @return ?array{0: float, 1: float} */
    private static function pairIn(string $s): ?array
    {
        if (preg_match('~^\s*(?:loc:)?\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$~', $s, $m)) {
            return self::pair($m[1], $m[2]);
        }
        return null;
    }

    /** 12°14'19.7"N 109°11'48.2"E @return ?array{0: float, 1: float} */
    private static function dms(string $s): ?array
    {
        $re = '~(\d{1,3})°\s*(\d{1,2})[\'′]\s*([\d.]+)["″]?\s*([NSEW])~u';
        if (preg_match_all($re, $s, $m, PREG_SET_ORDER) !== 2) return null;
        $v = [];
        foreach ($m as $g) {
            $d = (float)$g[1] + (float)$g[2] / 60 + (float)$g[3] / 3600;
            $v[$g[4]] = in_array($g[4], ['S', 'W'], true) ? -$d : $d;
        }
        $lat = $v['N'] ?? $v['S'] ?? null;
        $lng = $v['E'] ?? $v['W'] ?? null;
        return $lat !== null && $lng !== null ? self::pair((string)$lat, (string)$lng) : null;
    }

    /** @return ?array{0: float, 1: float} */
    private static function pair(string $lat, string $lng): ?array
    {
        $a = (float)$lat;
        $b = (float)$lng;
        if ($a < -90 || $a > 90 || $b < -180 || $b > 180 || ($a == 0.0 && $b == 0.0)) return null;
        return [round($a, 6), round($b, 6)];
    }
}
