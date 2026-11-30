<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * VietQR deeplinks that open a banking app with the transfer already
 * filled in. The guest pays from the same phone the Mini App runs on, so a
 * QR on that screen can't be scanned — this is the primary way to pay.
 *
 * Format: https://dl.vietqr.io/pay?app=<app>&ba=<account>@<bank>&am=<amount>&tn=<text>
 *
 * There is no common VietQR URI scheme every bank app registers, so the OS
 * can't offer «apps that pay VietQR»: each bank has its own link. Per
 * api.vietqr.io/v2/android-app-deeplinks only some apps take the amount and
 * reference from the link (autofill); the others only open, and the guest
 * types the details from the screen.
 */
final class BankLinks
{
    /** app id => [display name, fills amount + reference]; autofill first, then by installs */
    public const APPS = [
        'mb'    => ['MB Bank', true],
        'icb'   => ['VietinBank', true],
        'bidv'  => ['BIDV', true],
        'acb'   => ['ACB', true],
        'ocb'   => ['OCB', true],
        'vcb'   => ['Vietcombank', false],
        'tcb'   => ['Techcombank', false],
        'vpb'   => ['VPBank', false],
        'tpb'   => ['TPBank', false],
        'vba'   => ['Agribank', false],
        'vib-2' => ['VIB', false],
        'shb'   => ['SHB', false],
        'hdb'   => ['HDBank', false],
        'cake'  => ['Cake', false],
        'timo'  => ['Timo', false],
    ];

    /** @return list<array{app:string, name:string, url:string, autofill:bool}> */
    public static function for(string $account, string $bankCode, int $amountVnd, string $reference): array
    {
        $account  = trim($account);
        $bankCode = strtolower(trim($bankCode));
        if ($account === '' || $bankCode === '' || $amountVnd <= 0) return [];

        $out = [];
        foreach (self::APPS as $app => [$name, $autofill]) {
            $out[] = [
                'app'      => $app,
                'name'     => $name,
                'autofill' => $autofill,
                'url'      => 'https://dl.vietqr.io/pay?' . http_build_query([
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
