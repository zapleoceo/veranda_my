<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * QR images for payment (GD).
 *
 *   png()  — the bare code, for the Mini App to frame in HTML;
 *   card() — the Veranda payment card: dark background, white rounded frame
 *            with the gold border, «V» in the centre, the sum, reference and
 *            «VietQR · NAPAS 247» — what the bot sends and «Save QR» saves.
 *
 * Error correction Q (25%) leaves room for the centre logo; both are checked
 * to read back to the same payload.
 */
final class QrImage
{
    private const FONTS = [
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/truetype/ttf-dejavu/DejaVuSans-Bold.ttf',
        'C:/Windows/Fonts/arialbd.ttf',
    ];

    public static function png(string $payload, int $scale = 12): string
    {
        return (string)(new QRCode(self::options($scale)))->render($payload);
    }

    /** Styled card; falls back to the bare code when GD has no TrueType font. */
    public static function card(string $payload, string $amount, string $caption): string
    {
        $font = null;
        foreach (self::FONTS as $f) { if (is_file($f)) { $font = $f; break; } }
        if ($font === null || !function_exists('imagettftext')) return self::png($payload);

        $W = 900; $H = 1120;
        $im = imagecreatetruecolor($W, $H);
        imageantialias($im, true);
        $bg    = imagecolorallocate($im, 0x1c, 0x20, 0x28);
        $gold  = imagecolorallocate($im, 0xd3, 0x9a, 0x4f);
        $white = imagecolorallocate($im, 0xff, 0xff, 0xff);
        $ink   = imagecolorallocate($im, 0x1b, 0x12, 0x08);
        $muted = imagecolorallocate($im, 0x9a, 0xa0, 0xaa);
        imagefill($im, 0, 0, $bg);

        // Brand line.
        self::text($im, $font, 22, 'VERANDA · NHA TRANG', $W / 2, 80, $gold);

        // The code in a white frame with the gold ring.
        $qr = imagecreatefromstring(self::png($payload, 14));
        $qs = 560;
        $x0 = (int)(($W - $qs) / 2); $y0 = 130;
        self::roundRect($im, $x0 - 34, $y0 - 34, $x0 + $qs + 34, $y0 + $qs + 34, 52, $gold);
        self::roundRect($im, $x0 - 26, $y0 - 26, $x0 + $qs + 26, $y0 + $qs + 26, 46, $white);
        imagecopyresampled($im, $qr, $x0, $y0, 0, 0, $qs, $qs, imagesx($qr), imagesy($qr));
        imagedestroy($qr);
        // Centre logo (inside Q's error budget).
        $c = $W / 2; $cy = $y0 + $qs / 2; $L = 84;
        self::roundRect($im, (int)($c - $L / 2 - 8), (int)($cy - $L / 2 - 8), (int)($c + $L / 2 + 8), (int)($cy + $L / 2 + 8), 22, $white);
        self::roundRect($im, (int)($c - $L / 2), (int)($cy - $L / 2), (int)($c + $L / 2), (int)($cy + $L / 2), 18, $gold);
        self::text($im, $font, 44, 'V', $c, $cy + 17, $ink);

        // Sum, reference, scheme.
        self::text($im, $font, 64, $amount, $W / 2, 880, $white);
        self::text($im, $font, 26, $caption, $W / 2, 940, $muted);
        self::text($im, $font, 20, 'VIETQR · NAPAS 247', $W / 2, 990, $gold);
        self::text($im, $font, 20, 'Scan in any Vietnamese banking app', $W / 2, 1040, $muted);

        ob_start();
        imagepng($im, null, 6);
        imagedestroy($im);
        return (string)ob_get_clean();
    }

    private static function options(int $scale): QROptions
    {
        return new QROptions([
            'outputType'       => QROutputInterface::GDIMAGE_PNG,
            // Q (25%): room for the centre logo.
            'eccLevel'         => EccLevel::Q,
            'scale'            => max(4, min(20, $scale)),
            'quietzoneSize'    => 4,
            'outputBase64'     => false,
            'imageTransparent' => false,
        ]);
    }

    /** Centred TrueType text; $y is the baseline. */
    private static function text(\GdImage $im, string $font, float $size, string $s, float $cx, float $y, int $color): void
    {
        $b = imagettfbbox($size, 0, $font, $s);
        $w = $b[2] - $b[0];
        imagettftext($im, $size, 0, (int)round($cx - $w / 2 - $b[0]), (int)round($y), $color, $font, $s);
    }

    private static function roundRect(\GdImage $im, int $x1, int $y1, int $x2, int $y2, int $r, int $color): void
    {
        imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $color);
        imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $color);
        foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) {
            imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $color);
        }
    }
}
