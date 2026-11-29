<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * VietQR deeplinks that open a banking app with the transfer already
 * filled in. The guest pays from the same phone the Mini App runs on, so a
 * QR on that screen can't be scanned — this is the primary way to pay.
 *
 * Format: https://dl.vietqr.io/pay?app=<app>&ba=<account>@<bank>&am=<amount>&tn=<text>
 */
final class BankLinks
{
    /** app id => display name, the most used banks in Vietnam first */
    public const APPS = [
        'vcb'  => 'Vietcombank',
        'tcb'  => 'Techcombank',
        'mb'   => 'MB Bank',
        'bidv' => 'BIDV',
        'icb'  => 'VietinBank',
        'acb'  => 'ACB',
        'vpb'  => 'VPBank',
        'tpb'  => 'TPBank',
    ];

    /** @return list<array{app:string, name:string, url:string}> */
    public static function for(string $account, string $bankCode, int $amountVnd, string $reference): array
    {
        $account  = trim($account);
        $bankCode = strtolower(trim($bankCode));
        if ($account === '' || $bankCode === '' || $amountVnd <= 0) return [];

        $out = [];
        foreach (self::APPS as $app => $name) {
            $out[] = [
                'app'  => $app,
                'name' => $name,
                'url'  => 'https://dl.vietqr.io/pay?' . http_build_query([
                    'app' => $app,
                    'ba'  => $account . '@' . $bankCode,
                    'am'  => $amountVnd,
                    'tn'  => $reference,
                ], '', '&', PHP_QUERY_RFC3986),
            ];
        }
        return $out;
    }
}
