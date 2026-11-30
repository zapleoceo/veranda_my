<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

use App\Infrastructure\Config;

/**
 * Veranda's working hours as the site shows them (links/links_data.php — the
 * one place they are written), for the Mini App's «not taking orders» note,
 * with the link to the hours on the site.
 */
final class SiteHours
{
    /** @return array{lines: array<string, string>, url: string} lang => «Пн–Чт 10:00–22:00 · Пт–Вс 10:00–23:00» */
    public static function frontend(?string $dataFile = null): array
    {
        $lines = [];
        foreach (self::load($dataFile ?? dirname(__DIR__, 3) . '/links/links_data.php') as $lang => $row) {
            $h = (array)($row['hours'] ?? []);
            $text = implode(' · ', array_filter([trim((string)($h['line1'] ?? '')), trim((string)($h['line2'] ?? ''))]));
            if ($text !== '') $lines[$lang] = $text;
        }
        return ['lines' => $lines, 'url' => rtrim(preg_replace('#^http://#', 'https://', Config::baseUrl()) ?? '', '/') . '/#location'];
    }

    /** Reads $i18n from the site's data file without leaking its variables. */
    private static function load(string $file): array
    {
        if (!is_file($file)) return [];
        return (static function (string $f): array {
            $i18n = [];
            require $f;
            return is_array($i18n) ? $i18n : [];
        })($file);
    }
}
