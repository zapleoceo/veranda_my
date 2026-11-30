<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * A plain black-on-white PNG of a QR payload (GD). Banking apps scan it from
 * the screen and from the gallery; Telegram sends it as a photo.
 */
final class QrImage
{
    public static function png(string $payload, int $scale = 12): string
    {
        $options = new QROptions([
            'outputType'       => QROutputInterface::GDIMAGE_PNG,
            // Q (25%): room for the small logo the Mini App lays over the centre.
            'eccLevel'         => EccLevel::Q,
            'scale'            => max(4, min(20, $scale)),
            'quietzoneSize'    => 4,
            'outputBase64'     => false,
            'imageTransparent' => false,
        ]);
        return (string)(new QRCode($options))->render($payload);
    }
}
