<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * The text inside a VietQR code (NAPAS 247 «chuyển khoản nhanh» to an
 * account), EMVCo layout:
 *
 *   00 01 · 01 12 (dynamic: has an amount)
 *   38 { 00 A000000727 · 01 { 00 <bank BIN> · 01 <account> } · 02 QRIBFTTA }
 *   53 704 (VND) · 54 <amount> · 58 VN · 62 { 08 <purpose> } · 63 <CRC16>
 *
 * Every Vietnamese banking app reads it and fills account, amount and the
 * purpose (our VR<id> reference) — the same as img.vietqr.io, but built here
 * so the QR never depends on their image service.
 */
final class VietQrPayload
{
    public static function build(string $bankBin, string $account, int $amountVnd, string $purpose): string
    {
        $bin = preg_replace('/\D+/', '', $bankBin) ?? '';
        $acc = preg_replace('/[^0-9A-Za-z]+/', '', $account) ?? '';
        if (strlen($bin) !== 6 || $acc === '' || strlen($acc) > 19) {
            throw new \InvalidArgumentException('bad_account');
        }
        // Purpose: ASCII letters/digits/space only, as banks print it.
        $purpose = substr(trim(preg_replace('/[^0-9A-Za-z ]+/', '', $purpose) ?? ''), 0, 25);

        $s = self::f('00', '01')
            . self::f('01', $amountVnd > 0 ? '12' : '11')
            . self::f('38', self::f('00', 'A000000727') . self::f('01', self::f('00', $bin) . self::f('01', $acc)) . self::f('02', 'QRIBFTTA'))
            . self::f('53', '704')
            . ($amountVnd > 0 ? self::f('54', (string)$amountVnd) : '')
            . self::f('58', 'VN')
            . ($purpose !== '' ? self::f('62', self::f('08', $purpose)) : '')
            . '6304';
        return $s . self::crc16($s);
    }

    private static function f(string $id, string $value): string
    {
        return $id . str_pad((string)strlen($value), 2, '0', STR_PAD_LEFT) . $value;
    }

    /** CRC-16/CCITT-FALSE (poly 0x1021, init 0xFFFF), upper-case hex. */
    public static function crc16(string $data): string
    {
        $crc = 0xFFFF;
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($b = 0; $b < 8; $b++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }
        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }
}
