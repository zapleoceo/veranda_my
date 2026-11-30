<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Domain\VietQrPayload;
use App\Delivery\Services\QrImage;
use PHPUnit\Framework\TestCase;

final class VietQrPayloadTest extends TestCase
{
    public function test_payload_is_byte_for_byte_what_vietqr_io_encodes(): void
    {
        // Decoded from img.vietqr.io/image/970418-96247VQ9UU-qr_only.png?amount=30000&addInfo=VR1008 (2026-12-01).
        $this->assertSame(
            '00020101021238540010A00000072701240006970418011096247VQ9UU0208QRIBFTTA53037045405300005802VN62100806VR100863047A00',
            VietQrPayload::build('970418', '96247VQ9UU', 30000, 'VR1008'),
        );
        $this->assertSame('29B1', VietQrPayload::crc16('123456789'), 'CRC-16/CCITT-FALSE check value');
    }

    public function test_png_reads_back_to_the_payload(): void
    {
        if (!extension_loaded('gd')) $this->markTestSkipped('GD not loaded');
        $p = VietQrPayload::build('970418', '96247VQ9UU', 599000, 'VR1001');
        $png = QrImage::png($p);
        $this->assertStringStartsWith("\x89PNG", $png);
        $read = (string)(new \chillerlan\QRCode\QRCode(new \chillerlan\QRCode\QROptions(['readerUseImagickIfAvailable' => false])))->readFromBlob($png);
        $this->assertSame($p, $read);
    }

    public function test_styled_card_with_logo_still_reads_back(): void
    {
        if (!extension_loaded('gd')) $this->markTestSkipped('GD not loaded');
        $p = VietQrPayload::build('970418', '96247VQ9UU', 35000, 'VR1011');
        $png = QrImage::card($p, '35 000 ₫', 'VR1011 · BOKAREV STANISLAV');
        $this->assertStringStartsWith("\x89PNG", $png);
        $read = (string)(new \chillerlan\QRCode\QRCode(new \chillerlan\QRCode\QROptions(['readerUseImagickIfAvailable' => false])))->readFromBlob($png);
        $this->assertSame($p, $read, 'the centre logo stays within the error budget');
    }
}
