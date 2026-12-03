<?php

declare(strict_types=1);

namespace App\Payday3\Services;

use App\Payday3\Domain\ActualBalances;

/** Draw the balance card as a bounded PNG without browser or external assets. */
final class BalanceShotRenderer
{
    private const FONTS = [
        '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf',
        '/usr/share/fonts/truetype/ttf-dejavu/DejaVuSans.ttf',
        'C:/Windows/Fonts/arial.ttf',
    ];

    public static function png(ActualBalances $actual, array $poster, ?\DateTimeImmutable $now = null): string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
            throw new \RuntimeException('Создание снимка недоступно на сервере.');
        }
        $tz = new \DateTimeZone(BalanceShotStore::TZ);
        $stamp = ($now ?? new \DateTimeImmutable('now', $tz))->setTimezone($tz)->format('d.m.Y H:i');
        $font = null;
        if (function_exists('imagettftext') && (gd_info()['FreeType Support'] ?? false)) {
            foreach (self::FONTS as $candidate) {
                if (is_readable($candidate) && @imagettfbbox(13, 0, $candidate, 'A') !== false) {
                    $font = $candidate;
                    break;
                }
            }
        }
        $accounts = $poster['accounts'] ?? [];
        $shown = array_slice($accounts, 0, 60);
        // The original .pd3-balances card: compact header, dashed rows,
        // boxed actuals and an inline account table. No live controls or loading state.
        $width = 660;
        $unmapped = count($poster['unmapped'] ?? []);
        $warningHeight = $unmapped > 0 ? 29 : 0;
        $accountHeight = $shown !== [] ? 29 + count($shown) * 25 : 0;
        $overflowHeight = count($accounts) > count($shown) ? 22 : 0;
        $height = 247 + $warningHeight + $accountHeight + $overflowHeight;
        $im = imagecreatetruecolor($width, $height);
        if ($im === false) throw new \RuntimeException('Не удалось создать снимок.');
        $bg = imagecolorallocate($im, 15, 17, 23);       // --bg
        $surface = imagecolorallocate($im, 26, 29, 39); // --card
        $border = imagecolorallocate($im, 42, 45, 58);  // --border
        $text = imagecolorallocate($im, 226, 232, 240);
        $muted = imagecolorallocate($im, 154, 162, 178);
        $green = imagecolorallocate($im, 16, 185, 129);
        $red = imagecolorallocate($im, 239, 68, 68);
        $warn = imagecolorallocate($im, 252, 165, 165);
        $warnBg = imagecolorallocate($im, 48, 34, 44);
        imagefill($im, 0, 0, $bg);
        self::rounded($im, 0, 0, $width - 1, $height - 1, 15, $border);
        self::rounded($im, 1, 1, $width - 2, $height - 2, 14, $surface);

        // ASCII fallback remains legible when the production host has GD but no TTF.
        $label = static fn(string $ru, string $en): string => $font !== null ? $ru : $en;
        $draw = static function (string $s, int $x, int $y, int $color, int $size = 13, bool $right = false) use ($im, $font): void {
            if ($font !== null) {
                if ($right) {
                    $box = imagettfbbox($size, 0, $font, $s);
                    if ($box !== false) $x -= $box[2];
                }
                imagettftext($im, $size, 0, $x, $y, $color, $font, $s);
                return;
            }
            $s = preg_replace('/[^\x20-\x7e]/u', '?', $s) ?? '';
            imagestring($im, 5, $right ? $x - (strlen($s) * imagefontwidth(5)) : $x, $y - 14, $s, $color);
        };
        $fmt = static fn(?int $n): string => $n === null ? ($font !== null ? '—' : '-') : number_format($n, 0, '.', ' ');
        try {
            $draw($label('ИТОГОВЫЙ БАЛАНС', 'BALANCE SUMMARY'), 15, 27, $muted, 13);
            imageline($im, 1, 39, $width - 2, 39, $border);
            $draw($label('Снимок: ', 'Snapshot: ') . $stamp . $label(' (Вьетнам)', ' (Vietnam)'), 17, 61, $text, 13);
            $draw($label('Факт: ', 'Actual: ') . $actual->targetDate, 643, 61, $muted, 11, true);
            $draw('POSTER', 307, 85, $muted, 11, true);
            $draw($label('ФАКТ.', 'ACTUAL'), 476, 85, $muted, 11, true);
            $draw($label('Δ', 'DELTA'), 643, 85, $muted, 11, true);
            imageline($im, 1, 92, $width - 2, 92, $border);
            $rows = [
                ['andrey', $label('СС', 'SS'), $actual->andrey?->amount],
                ['vietnam', $label('Вьет.', 'Vietnam'), $actual->vietnam?->amount],
                ['cash', $label('Касса', 'Cash'), $actual->cash?->amount],
                ['stash', $label('Заначка', 'Stash'), $actual->stash?->amount],
            ];
            $rows[] = ['total', 'Total', array_sum(array_column($rows, 2))];
            foreach ($rows as $i => [$key, $name, $value]) {
                $y = 112 + 29 * $i;
                $p = $poster[$key] ?? null;
                $delta = $p === null || $value === null ? null : $value - $p;
                self::rounded($im, 355, $y - 17, 483, $y + 5, 6, $border);
                self::rounded($im, 356, $y - 16, 482, $y + 4, 5, $surface);
                $draw($name, 15, $y, $text);
                $draw($fmt($p), 307, $y, $muted, 13, true);
                if ($value !== null) $draw($fmt($value), 476, $y, $text, 13, true);
                $draw($fmt($delta), 643, $y, $delta === null ? $muted : ($delta < 0 ? $red : $green), 13, true);
                self::dashes($im, $y + 8, $width, $border);
            }
            $top = 238;
            if ($unmapped > 0) {
                self::rounded($im, 8, $top, $width - 9, $top + 22, 6, $warnBg);
                $draw($label('Не учтены в строках, но входят в Poster Total: ', 'Included in Poster Total but not listed above: ') . $unmapped, 16, $top + 16, $warn, 11);
                $top += $warningHeight;
            }
            if ($shown !== []) {
                imageline($im, 1, $top, $width - 2, $top, $border);
                $draw('ID', 59, $top + 18, $muted, 10, true);
                $draw($label('СЧЁТ', 'ACCOUNT'), 77, $top + 18, $muted, 10);
                $draw($label('БАЛАНС', 'BALANCE'), 643, $top + 18, $muted, 10, true);
                foreach ($shown as $i => $account) {
                    $y = $top + 43 + 25 * $i;
                    self::dashes($im, $y - 17, $width, $border);
                    $name = trim(preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $account['name']) ?? '');
                    $name = mb_strimwidth($name, 0, 36, '...', 'UTF-8');
                    $draw((string)$account['account_id'], 59, $y, $muted, 11, true);
                    $draw($name, 77, $y, $text, 11);
                    $draw($fmt($account['balance']), 643, $y, $text, 11, true);
                }
                if ($overflowHeight > 0) {
                    $draw($label('Показано 60 из ', 'Showing 60 of ') . count($accounts), 15, $height - 8, $muted, 11);
                }
            }
            ob_start();
            try {
                if (!imagepng($im, null, 6)) throw new \RuntimeException('Не удалось записать PNG.');
                $png = ob_get_contents();
                if (!is_string($png) || $png === '') throw new \RuntimeException('Снимок пуст.');
                return $png;
            } finally {
                ob_end_clean();
            }
        } finally {
            imagedestroy($im);
        }
    }
    private static function rounded(\GdImage $im, int $x, int $y, int $r, int $b, int $radius, int $color): void
    {
        imagefilledrectangle($im, $x + $radius, $y, $r - $radius, $b, $color);
        imagefilledrectangle($im, $x, $y + $radius, $r, $b - $radius, $color);
        foreach ([[$x + $radius, $y + $radius], [$r - $radius, $y + $radius],
                  [$x + $radius, $b - $radius], [$r - $radius, $b - $radius]] as [$cx, $cy]) {
            imagefilledellipse($im, $cx, $cy, 2 * $radius + 1, 2 * $radius + 1, $color);
        }
    }

    private static function dashes(\GdImage $im, int $y, int $width, int $color): void
    {
        for ($x = 11; $x < $width - 11; $x += 8) imageline($im, $x, $y, $x + 3, $y, $color);
    }

}
