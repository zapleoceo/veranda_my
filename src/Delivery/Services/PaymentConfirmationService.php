<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Domain\GuestOrder;
use App\Infrastructure\Logger;

/**
 * Prepay-only checkout: an order goes to Poster (and the kitchen, and
 * staff) only after its bank transfer is confirmed by SePay.
 *
 *   awaiting ──transfer «VR<id>» ≥ amount──▶ paid ──Poster write──▶ placed
 *      └── no money in PAY_WINDOW_MIN ──▶ expired (a late transfer still revives it)
 *
 * Used by the minute cron and by the guest's «Проверить оплату» button.
 */
final class PaymentConfirmationService
{
    /** Paid but still not in Poster after this long: staff must step in. */
    public const STUCK_AFTER_MIN = 10;

    /**
     * @param ?\Closure(): void $pullBank fetches fresh transfers from SePay
     * @param ?\Closure(string): void $alertStaff posts an HTML line to the staff chat
     * @param ?\Closure(int): bool $firstAlert true once per order (so staff hear once)
     */
    public function __construct(
        private readonly GuestOrderRepositoryInterface $orders,
        private readonly GuestPaymentService           $payments,
        private readonly OrderPlacementService         $placement,
        private readonly StageNotifier                 $notifier,
        private readonly ?\Closure                     $pullBank = null,
        private readonly ?\Closure                     $alertStaff = null,
        private readonly ?\Closure                     $firstAlert = null,
    ) {}

    /**
     * One guest's order: optionally pull the bank first, then mark paid and
     * hand over to Poster. Returns the order as it is now.
     */
    public function confirm(GuestOrder $o, \DateTimeImmutable $now, bool $pullBank): GuestOrder
    {
        if (!in_array($o->state, [GuestOrder::STATE_AWAITING, GuestOrder::STATE_EXPIRED], true)) return $o;
        if (!$o->isPaid()) {
            if ($pullBank) $this->pull();
            try {
                foreach ($this->payments->reconcile($now, [$o]) as $paid) $o = $paid;
            } catch (\Throwable $e) {
                $this->warn('reconcile failed', ['order' => $o->id, 'err' => $e->getMessage()]);
            }
        }
        if ($o->isReadyToSubmit()) {
            $o = $this->placement->submitPaid($o) ?? ($this->orders->find($o->id) ?? $o);
        }
        return $o;
    }

    /** @return array{paid:int, submitted:int, expired:int} */
    public function runCron(\DateTimeImmutable $now): array
    {
        $out = ['paid' => 0, 'submitted' => 0, 'expired' => 0];
        $since = $now->modify('-2 days');

        $waiting = $this->orders->awaitingPayment($since);
        if ($waiting) {
            $this->pull();
            $out['paid'] = count($this->payments->reconcile($now, $waiting));
        }
        foreach ($this->orders->readyToSubmit($since) as $o) {
            if ($this->placement->submitPaid($o) !== null) { $out['submitted']++; continue; }
            $this->alertIfStuck($o, $now);
        }
        $deadline = $now->modify('-' . StageNotifier::PAY_WINDOW_MIN . ' minutes');
        foreach ($this->orders->unpaidAwaiting($deadline) as $o) {
            if ($this->orders->markExpired($o->id)) {
                $out['expired']++;
                try { $this->notifier->expired($o); }
                catch (\Throwable $e) { $this->warn('expire notify failed', ['order' => $o->id, 'err' => $e->getMessage()]); }
            }
        }
        return $out;
    }

    /** A paid order Poster keeps refusing would otherwise only be in the log. */
    private function alertIfStuck(GuestOrder $o, \DateTimeImmutable $now): void
    {
        if ($this->alertStaff === null || $o->paidAt === null) return;
        if ($o->paidAt > $now->modify('-' . self::STUCK_AFTER_MIN . ' minutes')) return;
        if ($this->firstAlert !== null && !($this->firstAlert)($o->id)) return;
        try {
            ($this->alertStaff)(sprintf(
                '⚠️ <b>Оплаченный заказ №%d (%s) не удаётся передать в Poster</b> уже %d+ мин. Гость заплатил %s ₫ — оформите заказ вручную и свяжитесь с гостем.',
                $o->id, htmlspecialchars($o->reference()), self::STUCK_AFTER_MIN, number_format($o->payableVnd(), 0, '.', ' ')
            ));
        } catch (\Throwable $e) {
            $this->warn('stuck alert failed', ['order' => $o->id, 'err' => $e->getMessage()]);
        }
    }

    private function pull(): void
    {
        if ($this->pullBank === null) return;
        try {
            ($this->pullBank)();
        } catch (\Throwable $e) {
            $this->warn('sepay sync failed', ['err' => $e->getMessage()]);
        }
    }

    private function warn(string $msg, array $ctx): void
    {
        try { Logger::get()->warning('[tma/pay] ' . $msg, $ctx); }
        catch (\Throwable) { error_log('[tma/pay] ' . $msg); }
    }
}
