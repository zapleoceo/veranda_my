<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

use App\Delivery\Contracts\LinkExpanderInterface;
use App\Delivery\Domain\MapsLink;

/**
 * Follows a maps.app.goo.gl link hop by hop without downloading pages.
 * Guests paste these links, so every hop must stay on Google over https:
 * the server never fetches an arbitrary address on a guest's behalf.
 */
final class GoogleLinkExpander implements LinkExpanderInterface
{
    private const MAX_HOPS = 5;

    public function expand(string $url): ?string
    {
        $best = null; // last hop with at least a place name
        for ($i = 0; $i < self::MAX_HOPS; $i++) {
            if (!self::allowed($url)) return $best;
            if (!MapsLink::isShort($url)) {
                // Exact coordinates end the walk; a bare place name is kept
                // while later hops may still add the pin.
                if (MapsLink::coordinates($url) !== null) return $url;
                if (MapsLink::placeName($url) !== null) $best = $url;
            }
            $next = $this->location($url);
            if ($next === null) return $best ?? (MapsLink::isShort($url) ? null : $url);
            $url = $next;
        }
        return $best;
    }

    private static function allowed(string $url): bool
    {
        return strtolower((string)parse_url($url, PHP_URL_SCHEME)) === 'https' && MapsLink::isMapsLink($url);
    }

    /** The redirect target of one request, absolute. */
    private function location(string $url): ?string
    {
        $ch = curl_init($url);
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_NOBODY         => false,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36',
            CURLOPT_RANGE          => '0-0',
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
                if (stripos($line, 'location:') === 0) $headers[] = trim(substr($line, 9));
                return strlen($line);
            },
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($code < 300 || $code >= 400 || $headers === []) return null;
        $loc = end($headers);
        if (str_starts_with($loc, '/')) {
            $loc = 'https://' . parse_url($url, PHP_URL_HOST) . $loc;
        }
        return $loc;
    }
}
