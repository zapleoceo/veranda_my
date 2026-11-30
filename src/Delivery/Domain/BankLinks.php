<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * Opening the guest's banking app with the transfer filled in.
 *
 * VietQR link: https://dl.vietqr.io/pay?app=<app>&ba=<account>@<bank>&am=<amount>&tn=<text>
 *
 * What actually happens on Android (checked against dl.vietqr.io and the
 * Telegram Android sources, 2026-11-30):
 *   - dl.vietqr.io itself only redirects to `intent://…;package=<bank>` and
 *     never hands the amount to the app; a browser that blocks that redirect
 *     shows «Không mở được …» even when the app is installed;
 *   - an app that fills the transfer (registry flag autofill) does so when
 *     it receives the dl.vietqr.io https link itself, so the link is given
 *     straight to its package: intent://dl.vietqr.io/pay?…#Intent;scheme=https;package=…;end
 *   - a Mini App can only open http(s) (Telegram.WebApp.openLink), so it
 *     opens our /order/bank page, which fires that intent in the browser.
 * There is no VietQR scheme all bank apps register, so no system chooser.
 * iOS keeps the https link (universal links of the autofill apps).
 */
final class BankLinks
{
    /**
     * app id => [display name, fills amount + note, Android package, scheme, host]
     * Packages/schemes as dl.vietqr.io redirects to them; autofill per
     * api.vietqr.io/v2/android-app-deeplinks. Autofill first, then by installs.
     */
    public const APPS = [
        'mb'    => ['MB Bank', true, 'com.mbmobile', 'mbbank', ''],
        'icb'   => ['VietinBank', true, 'com.vietinbank.ipay', 'vietinbankipay', ''],
        'bidv'  => ['BIDV', true, 'com.vnpay.bidv', 'bidv.smartbanking.partner', 'payment'],
        'acb'   => ['ACB', true, 'mobile.acb.com.vn', 'acbone', ''],
        'ocb'   => ['OCB', true, 'vn.com.ocb.awe', 'newomni-app', ''],
        'vcb'   => ['Vietcombank', false, 'com.VCB', 'vietcombankmobile', ''],
        'tcb'   => ['Techcombank', false, 'vn.com.techcombank.bb.app', 'tcb', 'applink'],
        'vpb'   => ['VPBank', false, 'com.vnpay.vpbankonline', 'vpbankneo', ''],
        'tpb'   => ['TPBank', false, 'com.tpb.mb.gprsandroid', 'hydro', 'onboarding'],
        'vba'   => ['Agribank', false, 'com.vnpay.Agribank3g', 'agribankmobile', ''],
        'vib-2' => ['VIB', false, 'com.vib.myvib2', 'myvib2', 'myvib2.com.vn/data'],
        'shb'   => ['SHB', false, 'vn.shb.saha.mbanking', 'shbmobile', ''],
        'hdb'   => ['HDBank', false, 'com.vnpay.hdbank', 'hdbankmobile', ''],
        'cake'  => ['Cake', false, 'xyz.be.cake', 'cake.vn', ''],
        'timo'  => ['Timo', false, 'io.lifestyle.plus', 'plus', ''],
    ];

    /** @return list<array{app:string, name:string, url:string, autofill:bool}> */
    public static function for(string $account, string $bankCode, int $amountVnd, string $reference): array
    {
        $out = [];
        foreach (self::APPS as $app => [$name, $autofill]) {
            $url = self::https($app, $account, $bankCode, $amountVnd, $reference);
            if ($url === null) return [];
            $out[] = ['app' => $app, 'name' => $name, 'autofill' => $autofill, 'url' => $url];
        }
        return $out;
    }

    public static function https(string $app, string $account, string $bankCode, int $amountVnd, string $reference): ?string
    {
        $account  = trim($account);
        $bankCode = strtolower(trim($bankCode));
        if (!isset(self::APPS[$app]) || $account === '' || $bankCode === '' || $amountVnd <= 0) return null;
        return 'https://dl.vietqr.io/pay?' . http_build_query([
            'app' => $app,
            'ba'  => $account . '@' . $bankCode,
            'am'  => $amountVnd,
            'tn'  => $reference,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Android intent that gives the app the transfer (autofill apps) or just
     * opens it (the others). $fallback is loaded in the browser when the
     * intent can't be resolved (app missing, or no https filter).
     */
    public static function androidIntent(string $app, string $https, string $fallback): ?string
    {
        if (!isset(self::APPS[$app])) return null;
        [, $autofill, $package] = self::APPS[$app];
        $tail = ';package=' . $package . ';S.browser_fallback_url=' . rawurlencode($fallback) . ';end';
        return $autofill
            ? 'intent://' . substr($https, strlen('https://')) . '#Intent;scheme=https' . $tail
            : self::openIntent($app, $fallback);
    }

    /** Just opens the app (no transfer data), like dl.vietqr.io does. */
    public static function openIntent(string $app, string $fallback): ?string
    {
        if (!isset(self::APPS[$app])) return null;
        [, , $package, $scheme, $host] = self::APPS[$app];
        return 'intent://' . $host . '#Intent;scheme=' . $scheme . ';package=' . $package
            . ';S.browser_fallback_url=' . rawurlencode($fallback) . ';end';
    }

    public static function storeUrl(string $app): ?string
    {
        return isset(self::APPS[$app]) ? 'https://play.google.com/store/apps/details?id=' . self::APPS[$app][2] : null;
    }
}
