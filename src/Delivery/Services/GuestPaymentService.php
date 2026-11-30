<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Contracts\IncomingPaymentsInterface;
use App\Delivery\Domain\BankLinks;
use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\PaymentReference;
use App\Delivery\Domain\VietQrPayload;
use App\OnlineOrder\Contracts\PaymentQrProviderInterface;

/**
 * QR payment for Mini App orders: what to show the guest, and the
 * automatic reconciliation with incoming bank transfers seen by SePay.
 *
 * A transfer pays an order when its description carries the order's
 * reference (VR1001) and the amount covers the order total. Transfers
 * without the reference are left for the manager — matching on amount
 * alone would credit the wrong guest sooner or later.
 */
final class GuestPaymentService
{
    /** Transfers may land a little before our clock says the order existed. */
    private const CLOCK_SLACK_MIN = 5;

    public function __construct(
        private readonly PaymentQrProviderInterface    $qr,
        private readonly GuestOrderRepositoryInterface $orders,
        private readonly IncomingPaymentsInterface     $payments,
        private readonly string                        $bankCode,
    ) {}

    /** @return ?array payment block for the guest, null when QR isn't configured */
    public function view(GuestOrder $o): ?array
    {
        $ref = $o->reference();
        $qr  = $this->qr->qrFor($o->payableVnd(), $ref);
        if ($qr === null) return null;
        return [
            'reference'    => $ref,
            'amount_vnd'   => $o->payableVnd(),
            // Our own PNG (img.vietqr.io now serves SVG, which Telegram can't send).
            'qr_plain_url' => self::qrPath($o->payableVnd(), $ref),
            'qr_url'       => self::qrPath($o->payableVnd(), $ref),
            'account'      => $qr['account'],
            'account_name' => $qr['account_name'],
            'banks'        => BankLinks::for((string)$qr['account'], $this->bankCode, $o->payableVnd(), $ref),
        ];
    }

    /**
     * PNG of the VietQR code for our account (built here, see VietQrPayload);
     * null when payments aren't configured or the input is not ours to show.
     */
    public function qrPng(int $amountVnd, string $reference): ?string
    {
        if ($amountVnd <= 0 || $amountVnd > 100_000_000 || !preg_match('/^VR\d{1,10}$/', $reference)) return null;
        $qr = $this->qr->qrFor($amountVnd, $reference);
        if ($qr === null) return null;
        try {
            return QrImage::png(VietQrPayload::build((string)$qr['bank'], (string)$qr['account'], $amountVnd, $reference));
        } catch (\Throwable) {
            return null;
        }
    }

    /** Our QR image URL (relative; prefix the site for Telegram). */
    public static function qrPath(int $amountVnd, string $reference): string
    {
        return '/order/qr.png?' . http_build_query(['am' => $amountVnd, 'tn' => $reference]);
    }

    /**
     * What /order/bank needs to hand the transfer to one banking app on
     * Android. $step 'pay' gives the app the transfer; when that intent
     * can't be resolved the page comes back with 'open', which only starts
     * the app (and goes to Google Play when it isn't installed).
     */
    public function handoff(string $app, int $amountVnd, string $reference, string $selfUrl, string $step = 'pay'): ?array
    {
        if (!isset(BankLinks::APPS[$app]) || $amountVnd <= 0 || !preg_match('/^VR\d{1,10}$/', $reference)) return null;
        $qr = $this->qr->qrFor($amountVnd, $reference);
        if ($qr === null) return null;
        $https = BankLinks::https($app, (string)$qr['account'], $this->bankCode, $amountVnd, $reference);
        if ($https === null) return null;
        $store = (string)BankLinks::storeUrl($app);
        // No banking app takes the transfer from a link on Android (checked:
        // dl.vietqr.io only opens the app, and some apps — BIDV — refuse even
        // that). So the page opens the app at once and, when it can't, stays
        // with our QR to save and scan from the gallery: it never sends the
        // guest to Google Play.
        $manualUrl = $selfUrl . (str_contains($selfUrl, '?') ? '&' : '?') . 'step=manual';
        [$name] = BankLinks::APPS[$app];
        return [
            'app'          => $app,
            'name'         => $name,
            'manual'       => $step === 'manual',
            'autofill'     => false,
            'qr'           => self::qrPath($amountVnd, $reference),
            'intent'       => BankLinks::openIntent($app, $manualUrl),
            'https'        => $https,
            'store'        => $store,
            'account'      => (string)$qr['account'],
            'account_name' => (string)$qr['account_name'],
            'amount_vnd'   => $amountVnd,
            'reference'    => $reference,
        ];
    }

    /**
     * Mark every waiting QR order whose transfer arrived.
     *
     * @param GuestOrder[]|null $only limit to these orders (one guest's poll)
     * @return GuestOrder[] orders that became paid in this call
     */
    public function reconcile(\DateTimeImmutable $now, ?array $only = null): array
    {
        $pending = $only ?? $this->orders->awaitingPayment($now->modify('-2 days'));
        $pending = array_values(array_filter($pending, static fn(GuestOrder $o) => $o->needsPayment()));
        if (!$pending) return [];

        $byId = [];
        $since = $now;
        foreach ($pending as $o) {
            $byId[$o->id] = $o;
            if ($o->createdAt < $since) $since = $o->createdAt;
        }

        $paid = [];
        foreach ($this->payments->since($since->modify('-' . self::CLOCK_SLACK_MIN . ' minutes')) as $p) {
            // One transfer pays one order: "VR1001 VR1002" with money for one
            // must not mark both paid. The table also refuses a reused sepay_id.
            foreach (PaymentReference::find($p['text']) as $orderId) {
                $o = $byId[$orderId] ?? null;
                if ($o === null || $p['amount_vnd'] < $o->payableVnd()) continue;
                $at = new \DateTimeImmutable($p['at']);
                if ($at < $o->createdAt->modify('-' . self::CLOCK_SLACK_MIN . ' minutes')) continue;
                if ($this->orders->markPaid($o->id, $p['sepay_id'], $now)) {
                    $paid[] = $o->withPaidAt($now);
                    unset($byId[$orderId]);
                    break;
                }
            }
        }
        return $paid;
    }
}
