<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Data\QRMatrix;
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
        // Centre: the Veranda mark (as in links/favicon.svg) in the cleared logo space.
        self::logo($im, (int)($W / 2), (int)($y0 + $qs / 2), 92);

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
        $ink  = [20, 24, 31];    // charcoal dots
        $gold = [150, 102, 40];  // finder frames in Veranda gold, dark enough to scan
        $white = [255, 255, 255];
        return new QROptions([
            'outputType'          => QROutputInterface::GDIMAGE_PNG,
            // Q (25%) and a cleared centre for the logo.
            'eccLevel'            => EccLevel::H, // 30%: required for the cleared logo centre
            'addLogoSpace'        => true,
            'logoSpaceWidth'      => 9,
            'logoSpaceHeight'     => 9,
            'scale'               => max(4, min(20, $scale)),
            'quietzoneSize'       => 4,
            'outputBase64'        => false,
            'imageTransparent'    => false,
            // Round dots; finders and alignment stay square (scanners lean on them).
            'drawCircularModules' => true,
            'circleRadius'        => 0.48,
            // The library's 10× supersampling runs out of memory at our scale; GD antialias is enough.
            'gdImageUseUpscale'   => false,
            'keepAsSquare'        => [QRMatrix::M_FINDER_DARK, QRMatrix::M_FINDER_DOT, QRMatrix::M_ALIGNMENT_DARK],
            'moduleValues'        => [
                QRMatrix::M_FINDER_DARK    => $gold,
                QRMatrix::M_FINDER_DOT     => $ink,
                QRMatrix::M_ALIGNMENT_DARK => $gold,
                QRMatrix::M_DATA_DARK      => $ink,
                QRMatrix::M_TIMING_DARK    => $ink,
                QRMatrix::M_FORMAT_DARK    => $ink,
                QRMatrix::M_VERSION_DARK   => $ink,
                QRMatrix::M_DARKMODULE     => $ink,
                QRMatrix::M_FINDER         => $white,
                QRMatrix::M_DATA           => $white,
                QRMatrix::M_LOGO           => $white,
                QRMatrix::M_QUIETZONE      => $white,
                QRMatrix::M_SEPARATOR      => $white,
            ],
        ]);
    }

    /**
     * The Veranda mark from links/favicon.svg (64×64): black rounded square,
     * gold «V» path M18 18h6l8 20 8-20h6L36 46h-8Z — drawn centred at $cx,$cy.
     */
    public static function logo(\GdImage $im, int $cx, int $cy, int $size): void
    {
        $k = $size / 64;
        $x0 = $cx - $size / 2; $y0 = $cy - $size / 2;
        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 0, 0, 0);
        $gold  = imagecolorallocate($im, 0xB8, 0x87, 0x46);
        $ring = (int)round(6 * $k);
        self::roundRect($im, (int)($x0 - $ring), (int)($y0 - $ring), (int)($x0 + $size + $ring), (int)($y0 + $size + $ring), (int)round(18 * $k), $white);
        self::roundRect($im, (int)$x0, (int)$y0, (int)($x0 + $size), (int)($y0 + $size), (int)round(16 * $k), $black);
        $p = [[18, 18], [24, 18], [32, 38], [40, 18], [46, 18], [36, 46], [28, 46]];
        $pts = [];
        foreach ($p as [$x, $y]) { $pts[] = (int)round($x0 + $x * $k); $pts[] = (int)round($y0 + $y * $k); }
        imagefilledpolygon($im, $pts, $gold);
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
