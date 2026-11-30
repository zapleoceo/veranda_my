<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Contracts\IncomingPaymentsInterface;
use App\Delivery\Domain\BankLinks;
use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\PaymentReference;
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
            'qr_plain_url' => (string)($qr['qr_plain_url'] ?? $qr['qr_url']),
            'qr_url'       => $qr['qr_url'],
            'account'      => $qr['account'],
            'account_name' => $qr['account_name'],
            'banks'        => BankLinks::for((string)$qr['account'], $this->bankCode, $o->payableVnd(), $ref),
        ];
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
        $openUrl = $selfUrl . (str_contains($selfUrl, '?') ? '&' : '?') . 'step=open';
        [$name, $autofill] = BankLinks::APPS[$app];
        return [
            'app'          => $app,
            'name'         => $name,
            'autofill'     => $autofill && $step === 'pay',
            'intent'       => $step === 'open' ? BankLinks::openIntent($app, $store) : BankLinks::androidIntent($app, $https, $openUrl),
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
