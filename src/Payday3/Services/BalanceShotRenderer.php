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
        if (function_exists('imagettftext')) {
            foreach (self::FONTS as $candidate) {
                if (is_readable($candidate)) { $font = $candidate; break; }
            }
        }
        $accounts = $poster['accounts'] ?? [];
        $shown = array_slice($accounts, 0, 60);
        $height = 338 + (count($shown) > 0 ? 42 + count($shown) * 27 : 0);
        $im = imagecreatetruecolor(960, $height);
        if ($im === false) throw new \RuntimeException('Не удалось создать снимок.');
        $bg = imagecolorallocate($im, 15, 23, 42);
        $stripe = imagecolorallocate($im, 28, 39, 59);
        $white = imagecolorallocate($im, 245, 248, 255);
        $muted = imagecolorallocate($im, 168, 185, 208);
        $gold = imagecolorallocate($im, 239, 193, 111);
        $green = imagecolorallocate($im, 117, 230, 178);
        $red = imagecolorallocate($im, 255, 145, 150);
        imagefill($im, 0, 0, $bg);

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
        $fmt = static fn(?int $n): string => $n === null ? '-' : number_format($n, 0, '.', ' ');
        try {
            $draw($label('Итоговый баланс', 'Balance summary'), 24, 39, $gold, 23);
            $draw($stamp . ' ICT  |  VND', 936, 34, $muted, 12, true);
            $draw($label('Дата факта: ', 'Actual date: ') . $actual->targetDate, 24, 68, $muted, 11);
            $draw($label('Счёт', 'Account'), 24, 100, $muted);
            $draw('Poster', 490, 100, $muted, 13, true);
            $draw($label('Факт', 'Actual'), 710, 100, $muted, 13, true);
            $draw($label('Разница', 'Difference'), 936, 100, $muted, 13, true);
            $rows = [
                ['andrey', $label('СС', 'SS'), $actual->andrey?->amount],
                ['vietnam', $label('Вьетнам', 'Vietnam'), $actual->vietnam?->amount],
                ['cash', $label('Касса', 'Cash'), $actual->cash?->amount],
                ['stash', $label('Заначка', 'Stash'), $actual->stash?->amount],
            ];
            // Match the on-screen calculation even if an older saved row had a stale total.
            $sum = array_sum(array_column($rows, 2));
            $rows[] = ['total', $label('Итого', 'Total'), $sum];
            foreach ($rows as $i => [$key, $name, $value]) {
                $y = 135 + 35 * $i;
                if ($i % 2 === 0) imagefilledrectangle($im, 14, $y - 22, 946, $y + 8, $stripe);
                $p = $poster[$key] ?? null;
                $delta = $p === null || $value === null ? null : $value - $p;
                $draw($name, 24, $y, $white);
                $draw($fmt($p), 490, $y, $white, 13, true);
                $draw($fmt($value), 710, $y, $white, 13, true);
                $draw($fmt($delta), 936, $y, $delta === null ? $muted : ($delta < 0 ? $red : $green), 13, true);
            }
            $unmapped = count($poster['unmapped'] ?? []);
            if ($unmapped > 0) {
                $draw($label("Счета вне основных строк, учтены в Poster итого: ", "Accounts counted only in Poster total: ") . $unmapped, 24, 310, $gold, 11);
            }
            if ($shown !== []) {
                $draw($label('Счета Poster', 'Poster accounts'), 24, 353, $gold, 14);
                foreach ($shown as $i => $account) {
                    $y = 378 + 27 * $i;
                    $name = trim(preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $account['name']) ?? '');
                    $name = mb_strimwidth($name, 0, 43, '...', 'UTF-8');
                    $draw('#' . $account['account_id'] . '  ' . $name, 24, $y, $white, 12);
                    $draw($fmt($account['balance']), 936, $y, $white, 12, true);
                }
                if (count($accounts) > count($shown)) {
                    $draw($label('Показано 60 из ', 'Showing 60 of ') . count($accounts), 24, $height - 9, $muted, 11);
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
}
