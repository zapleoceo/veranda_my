<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Contracts\PosterOrderFeedInterface;
use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\GuestProfile;
use App\Delivery\Domain\OrderAppError;
use App\Delivery\Domain\OrderLine;
use App\Delivery\Domain\PaymentReference;
use App\Delivery\Domain\PlaceOrderRequest;
use App\Delivery\Domain\TelegramContact;
use App\Delivery\Domain\TelegramUser;
use App\Delivery\Infrastructure\OrderAppConfig;
use App\Infrastructure\Logger;
use App\OnlineOrder\Contracts\IncomingOrderWriterInterface;
use App\OnlineOrder\Domain\DeliveryAddress;
use App\OnlineOrder\Domain\IncomingOrderDraft;
use App\OnlineOrder\Services\DeliveryQuoteService;
use App\Order\Domain\CartLine;
use App\Order\Domain\PricedCart;
use App\Order\Domain\PricedLine;
use App\Order\Services\CartPricer;

/**
 * Checkout of the guest Mini App. The server decides everything that costs
 * money: prices come from the live Poster menu, the discount from the
 * guest's Poster card, the delivery fee and zone from the quote service.
 * The browser only states intent.
 *
 * Order of writes: reserve our order number (it is the payment reference),
 * write the Poster incoming order, mark ours placed. If Poster fails, ours
 * is marked failed and the guest sees a clear error — no half orders.
 */
final class OrderPlacementService
{
    public function __construct(
        private readonly GuestAccountService           $accounts,
        private readonly GuestMenuService              $menu,
        private readonly CartPricer                    $pricer,
        private readonly DeliveryQuoteService          $quotes,
        private readonly IncomingOrderWriterInterface  $poster,
        private readonly GuestOrderRepositoryInterface $orders,
        private readonly StageNotifier                 $notifier,
        private readonly OrderAppConfig                $config,
        private readonly ?PosterOrderFeedInterface     $feed = null,
        private readonly ?LocationService              $locations = null,
        /** Owner's rules (/admin/payments): flat fee, free threshold, cash limit. */
        private readonly ?\App\Delivery\Infrastructure\DeliveryRules $rules = null,
        /** Orders off (no shift, before 10:00, paused by staff): nothing is placed. */
        private readonly ?OrderIntake $intake = null,
    ) {}

    /** First line of the Poster comment; also how a lost create is found again. */
    public static function marker(int $id): string
    {
        return 'TELEGRAM MINI APP · заказ №' . $id;
    }

    private function recover(int $id): ?int
    {
        if ($this->feed === null) return null;
        try {
            return $this->feed->findIncomingByMarker(self::marker($id));
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param null|\Closure(int):void $onReserved records the caller's durable correlation before any order write to Poster */
    public function place(TelegramUser $user, PlaceOrderRequest $req, \DateTimeImmutable $now, ?int $maxTotalVnd = null, ?\Closure $onReserved = null): GuestOrder
    {
        if ($onReserved !== null && $req->payMethod === GuestOrder::PAY_QR) {
            throw new OrderAppError('pay_invalid');
        }
        $profile = $this->accounts->profile($user) ?? throw new OrderAppError('login_required', 401);

        if ($this->intake !== null && !$this->intake->isOpen()) {
            $this->intake->noteMissed($user->id);
            throw new OrderAppError('intake_closed', 409);
        }

        if ($req->mode === GuestOrder::MODE_PICKUP && !$this->config->pickupEnabled()) {
            throw new OrderAppError('pickup_disabled');
        }
        if ($req->payMethod === GuestOrder::PAY_CASH && $this->rules === null && !$this->config->cashEnabled()) {
            throw new OrderAppError('cash_disabled');
        }
        if ($req->payMethod === GuestOrder::PAY_QR && !$this->config->shop->isPaymentConfigured()) {
            throw new OrderAppError('qr_unavailable');
        }
        $window = $now->modify('-' . $this->config->throttleWindowMin() . ' minutes');
        if ($this->orders->countSince($user->id, $window) >= $this->config->throttleMax()) {
            throw new OrderAppError('throttled', 429);
        }

        try {
            $scheduledAt = $req->scheduledAt($now, $this->config->minLeadMin());
        } catch (\InvalidArgumentException $e) {
            throw new OrderAppError($e->getMessage());
        }

        // ── Prices from the live menu ───────────────────────────────
        try {
            $catalog = $this->menu->liveCatalog(
                $req->mode === GuestOrder::MODE_DELIVERY, $now->getTimestamp(), $scheduledAt?->getTimestamp(),
            );
            $priced = $this->pricer->price($req->lines, $catalog);
        } catch (\InvalidArgumentException $e) {
            throw new OrderAppError('menu_changed', 409, $e);
        } catch (\Throwable $e) {
            throw new OrderAppError('poster_unavailable', 502, $e);
        }
        $min = $this->config->shop->minOrderVnd();
        if ($min > 0 && $priced->totalVnd() < $min) {
            throw new OrderAppError('min_order');
        }
        $discountPct = $profile->discountPct();
        $amount = $priced->totalAfterDiscountVnd($discountPct);

        // ── Where it goes ───────────────────────────────────────────
        $address = null; $feeVnd = 0; $travelMin = 0;
        if ($req->mode === GuestOrder::MODE_DELIVERY) {
            $address = $this->resolveAddress($profile, $req);
            $q = $this->quotes->quoteFor($address);
            $quote = $q['quote'];
            // Nobody knows where this is: refuse before any write. The guest
            // fixes the address (pin, link) and tries again.
            if ($q['point'] === null) {
                throw new OrderAppError('address_unresolved');
            }
            if (!$quote->available && $quote->reason === 'out_of_zone') {
                throw new OrderAppError('out_of_zone');
            }
            // A known point the provider couldn't price (not configured, API
            // down): the order goes with the fee left to the manager, shown as
            // such everywhere (delivery_fee_known=false), never as «free».
            if ($q['point'] !== null && $address->point === null) {
                $address = new DeliveryAddress($address->text, $q['point'], $address->apartment, $address->note);
            }
            // Owner's flat fee, free from the threshold (food after discount).
            $feeVnd    = $quote->available ? ($this->rules?->feeFor($amount) ?? $quote->feeVnd) : 0;
            $travelMin = $quote->etaMinutes
                ?? ($quote->distanceKm !== null ? (int)round($quote->distanceKm * 3.2 + 4) : 20);
        }

        // What the guest pays: food + delivery.
        $payable = $amount + $feeVnd;
        if ($maxTotalVnd !== null && ($maxTotalVnd < 1 || $payable > $maxTotalVnd)) {
            throw new OrderAppError('price_changed', 409);
        }

        // Cash only below the limit; from it the order is prepaid in full.
        if ($req->payMethod === GuestOrder::PAY_CASH && $this->rules !== null && !$this->rules->cashAllowedFor($payable)) {
            throw new OrderAppError($this->rules->cashEnabled() ? 'cash_limit' : 'cash_disabled');
        }

        // ── Deposit: the balance on the Poster card, minus deposit orders
        // the cashier hasn't closed yet (Poster debits only at closing).
        // Nothing is debited here: the cashier closes the check with the
        // deposit, so the write-off is tied to the check as at the till.
        $depositLeft = 0;
        if ($req->payMethod === GuestOrder::PAY_DEPOSIT) {
            if (!$this->config->depositEnabled()) throw new OrderAppError('deposit_disabled');
            $depositLeft = max(0, $profile->depositVnd) - $this->orders->depositInFlight($profile->clientId, $now->modify('-2 days'));
            if ($payable > $depositLeft) throw new OrderAppError('deposit_insufficient');
        }


        $lines = array_map(fn(PricedLine $l) => $this->snapshot($l), $priced->lines);
        $serviceMode = $req->mode === GuestOrder::MODE_DELIVERY ? IncomingOrderDraft::MODE_DELIVERY : IncomingOrderDraft::MODE_PICKUP;
        $tail = $this->commentTail($req, $priced, $profile, $amount, $feeVnd, $scheduledAt, $address?->point, $user);
        // The order is attached to the card by client_id; the name on the
        // incoming order is only what the cashier reads, so it goes whole.
        $guestName = $profile->displayName() !== '' ? $profile->displayName() : $user->displayName();
        // Phone and Telegram on the card too (comment: empty or ours only).
        $this->accounts->rememberTelegram($profile, $user);

        // The guest's name for a new address goes with its point; Poster
        // adds the address itself to the card when the order is written.
        if ($req->newAddress !== null) {
            $this->accounts->rememberLabel($profile->clientId, $address?->point?->lat, $address?->point?->lng, $req->label);
        }

        // ── Prepaid (QR): ours only until the transfer arrives ──────
        // Nothing reaches Poster, the kitchen or staff before the money is
        // on the account; submitPaid() writes it then.
        if ($req->payMethod === GuestOrder::PAY_QR) {
            $id = $this->orders->reserve(
                $user->id, $profile->clientId, $req->mode, $req->payMethod, $amount, $discountPct, $feeVnd,
                $address?->fullText() ?? '', $travelMin, $lines, $scheduledAt, $now,
                GuestOrder::STATE_AWAITING,
                [
                    'service_mode' => $serviceMode,
                    'cart'         => array_map(static fn(CartLine $l) => [
                        'product_id' => $l->productId, 'count' => $l->count, 'modificator_id' => $l->modificatorId,
                        'modifications' => $l->modifications, 'comment' => $l->comment,
                    ], $priced->cartLines()),
                    'comment_tail' => $tail,
                    'address'      => $address === null ? null : [
                        'address' => $address->text, 'apartment' => $address->apartment, 'note' => $address->note,
                        'lat' => $address->point?->lat, 'lng' => $address->point?->lng,
                    ],
                    'labels'       => $this->labels($priced),
                ],
                $address?->point?->lat, $address?->point?->lng,
            );
            $order = $this->orders->find($id) ?? throw new OrderAppError('internal', 500);
            try {
                $this->notifier->awaitingPayment($order);
            } catch (\Throwable $e) {
                $this->log('notify failed', ['order' => $id, 'err' => $e->getMessage()]);
            }
            return $order;
        }

        // ── Pay at the till / courier: straight to Poster ───────────
        $id = $this->orders->reserve(
            $user->id, $profile->clientId, $req->mode, $req->payMethod, $amount, $discountPct, $feeVnd,
            $address?->fullText() ?? '', $travelMin, $lines, $scheduledAt, $now,
            GuestOrder::STATE_CREATING, null, $address?->point?->lat, $address?->point?->lng,
        );
        if ($onReserved !== null) {
            try {
                $onReserved($id);
            } catch (\Throwable $e) {
                // Without a durable correlation the caller cannot safely find
                // a possibly delivered result. Stop before writing to Poster.
                $this->orders->markFailed($id);
                throw new OrderAppError('receipt_unavailable', 503, $e);
            }
        }
        $incomingId = $this->writeToPoster($id, new IncomingOrderDraft(
            phone:            self::posterPhone($profile->phone),
            firstName:        $guestName,
            lastName:         '',
            serviceMode:      $serviceMode,
            lines:            $priced->cartLines(),
            comment:          self::marker($id) . "\n" . $this->payLine($req->mode, $req->payMethod, $payable, $id, $depositLeft) . "\n" . $tail,
            address:          $address,
            deliveryPriceVnd: $feeVnd,
            clientId:         $profile->clientId,
            deliveryTime:     $scheduledAt,
        ), true);
        $this->orders->markPlaced($id, (int)$incomingId);

        $order = $this->orders->find($id) ?? throw new OrderAppError('internal', 500);
        try {
            $this->notifier->placed($order, $guestName, $this->labels($priced));
        } catch (\Throwable $e) {
            $this->log('notify failed', ['order' => $id, 'err' => $e->getMessage()]);
        }
        return $order;
    }

    /**
     * Read-only evidence for the existing pickup; never create a second order.
     * The supplied ID must be the already reserved order for this exact guest.
     * 'placed' proves only incoming order creation, not readiness or payment.
     *
     * @return ?array{order_id:int,poster_incoming_id:int,total_vnd:int,mode:string,pay:string}
     */
    public function existingPickup(TelegramUser $user, int $id): ?array
    {
        $order = $this->orders->find($id);
        if ($order === null || $order->tgUserId !== $user->id || $order->mode !== GuestOrder::MODE_PICKUP
            || !in_array($order->payMethod, [GuestOrder::PAY_CASH, GuestOrder::PAY_DEPOSIT], true)) return null;
        $incoming = $order->state === GuestOrder::STATE_PLACED ? $order->incomingOrderId : null;
        if (($incoming ?? 0) <= 0 && in_array($order->state, [GuestOrder::STATE_CREATING, GuestOrder::STATE_FAILED], true)) {
            $incoming = $this->recover($order->id);
        }
        if (($incoming ?? 0) <= 0) return null;
        return ['order_id' => $order->id, 'poster_incoming_id' => $incoming, 'total_vnd' => $order->payableVnd(),
            'mode' => $order->mode, 'pay' => $order->payMethod];
    }

    /**
     * Read-only comparison of the expected guest card to the actual incoming
     * order and linked check. Only the original Telegram owner may inspect.
     * Never disclose a different guest's ID or infer payment from an order.
     */
    public function pickupGuestProof(TelegramUser $user, int $id): ?array
    {
        $order = $this->orders->find($id);
        if ($order === null || $order->tgUserId !== $user->id || $order->mode !== GuestOrder::MODE_PICKUP
            || $order->clientId <= 0) return null;
        $out = ['local_guest_bound' => true, 'incoming_guest' => 'unknown', 'check_guest' => 'unknown',
            'transaction_id' => null, 'transaction_status' => null];
        if ($this->feed === null) return $out;
        $incomingId = $order->incomingOrderId;
        if (($incomingId ?? 0) <= 0 && in_array($order->state, [GuestOrder::STATE_CREATING, GuestOrder::STATE_FAILED], true)) {
            $incomingId = $this->recover($id);
        }
        $txId = $order->transactionId;
        if (($incomingId ?? 0) > 0) {
            try {
                $incoming = $this->feed->incomingOrder($incomingId);
                if ($incoming !== null) {
                    $out['incoming_guest'] = self::guestMatch($order->clientId, $incoming['client_id'] ?? null);
                    // Poster is authoritative if it returns a linked check.
                    $txId = $incoming['transaction_id'] ?? $txId;
                }
            } catch (\Throwable) { /* Receipt remains valid; this evidence is unavailable. */ }
        }
        if (($txId ?? 0) > 0) {
            $out['transaction_id'] = $txId;
            try {
                $check = $this->feed->check($txId);
                if ($check !== null) {
                    $out['check_guest'] = self::guestMatch($order->clientId, $check['client_id'] ?? null);
                    $out['transaction_status'] = $check['status'];
                }
            } catch (\Throwable) { /* No inferred guest or payment. */ }
        }
        return $out;
    }

    private static function guestMatch(int $expected, ?int $actual): string
    {
        if ($actual === null) return 'unknown';
        if ($actual === 0) return 'not_linked';
        return $actual === $expected ? 'matched' : 'different';
    }

    /**
     * The transfer for a prepaid order arrived: write it to Poster as
     * prepaid and tell everyone. Safe to call again: a failed write stays
     * «paid, not submitted» and the cron retries; a lost answer is found
     * again by the marker, so nothing is created twice.
     */
    public function submitPaid(GuestOrder $o): ?GuestOrder
    {
        if (!$o->isReadyToSubmit()) return null;
        // The cron and the guest's poll can both see «paid, not submitted»:
        // only the lock holder writes, and it re-reads the order first.
        if (!$this->orders->lockSubmit($o->id)) return null;
        try {
            $fresh = $this->orders->find($o->id);
            return $fresh !== null && $fresh->isReadyToSubmit() ? $this->submitLocked($fresh) : null;
        } finally {
            $this->orders->unlockSubmit($o->id);
        }
    }

    private function submitLocked(GuestOrder $o): ?GuestOrder
    {
        $d = $this->orders->draft($o->id);
        if ($d === null) {
            $this->log('prepaid order has no draft', ['order' => $o->id]);
            return null;
        }
        $card = $this->accounts->card($o->clientId);
        $guestName = $card?->displayName() ?? '';
        $address = is_array($d['address'] ?? null) ? DeliveryAddress::fromInput($d['address']) : null;

        $incomingId = $this->writeToPoster($o->id, new IncomingOrderDraft(
            phone:            self::posterPhone($card?->phone ?? ''),
            firstName:        $guestName !== '' ? $guestName : 'Гость Telegram',
            lastName:         '',
            serviceMode:      (int)($d['service_mode'] ?? IncomingOrderDraft::MODE_PICKUP),
            lines:            array_map([CartLine::class, 'fromInput'], (array)($d['cart'] ?? [])),
            comment:          self::marker($o->id) . "\n" . $this->payLine($o->mode, GuestOrder::PAY_QR, $o->payableVnd(), $o->id) . "\n" . (string)($d['comment_tail'] ?? ''),
            address:          $address,
            deliveryPriceVnd: $o->deliveryFeeVnd,
            clientId:         $o->clientId,
            deliveryTime:     $o->scheduledAt,
            prepaidVnd:       $o->payableVnd(),
        ), false);
        if ($incomingId === null) return null;

        $this->orders->markPlaced($o->id, $incomingId);
        $order = $this->orders->find($o->id);
        if ($order === null) return null;
        try {
            $this->notifier->placed($order, $guestName, array_map('strval', (array)($d['labels'] ?? [])));
        } catch (\Throwable $e) {
            $this->log('notify failed', ['order' => $o->id, 'err' => $e->getMessage()]);
        }
        return $order;
    }

    /** @return ?int incoming order id; null (or OrderAppError when $fail) if Poster refused */
    private function writeToPoster(int $id, IncomingOrderDraft $draft, bool $fail): ?int
    {
        try {
            return $this->poster->write($draft);
        } catch (\Throwable $e) {
            // A timeout may hide an order Poster did create: look for our
            // marker before giving up, so a retry doesn't make a duplicate.
            $incomingId = $this->recover($id);
            if ($incomingId !== null) {
                $this->log('poster write answered with an error but the order exists', ['order' => $id, 'incoming' => $incomingId]);
                return $incomingId;
            }
            $this->log('poster write failed', ['order' => $id, 'err' => $e->getMessage()]);
            if (!$fail) return null;
            $this->orders->markFailed($id);
            throw new OrderAppError('poster_unavailable', 502, $e);
        }
    }

    private function resolveAddress(GuestProfile $profile, PlaceOrderRequest $req): DeliveryAddress
    {
        if ($req->addressId !== null) {
            $saved = $profile->address($req->addressId) ?? throw new OrderAppError('address_unknown');
            $a = $saved->toDeliveryAddress();
        } else {
            $a = $req->newAddress ?? throw new OrderAppError('address_required');
        }
        return $this->locations?->enrich($a) ?? $a;
    }

    private function snapshot(PricedLine $l): OrderLine
    {
        [$prep, $tracked] = $this->menu->prepFor($l->item);
        return new OrderLine(
            productId: $l->item->id,
            name:      $l->label,
            qty:       $l->line->count,
            sumVnd:    $l->sumVnd,
            prepMin:   $prep,
            cooked:    $tracked,
            photo:     $l->item->photoUrl,
        );
    }

    /** @return string[] "Борщ × 2" for humans */
    private function labels(PricedCart $priced): array
    {
        return array_map(static function (PricedLine $l): string {
            $q = $l->line->count;
            $qty = $q == (int)$q ? (string)(int)$q : (string)$q;
            return $l->label . ' × ' . $qty . ($l->line->comment !== '' ? ' (' . $l->line->comment . ')' : '');
        }, $priced->lines);
    }

    /**
     * The phone field of a Poster incoming order: Vietnamese numbers only —
     * Poster refuses others there (error 155); the comment always carries it.
     */
    private static function posterPhone(string $phone): string
    {
        return str_starts_with($phone, '+84') ? $phone : '';
    }

    /** Second line of the Poster comment: how it is paid. */
    private function payLine(string $mode, string $payMethod, int $amount, int $id, int $depositLeft = 0): string
    {
        $money = number_format($amount, 0, '.', ' ') . ' ₫';
        if ($payMethod === GuestOrder::PAY_QR) {
            return 'ОПЛАЧЕНО ЗАРАНЕЕ: QR-перевод ' . $money . ', назначение ' . PaymentReference::for($id) . ' (подтверждено SePay)';
        }
        if ($payMethod === GuestOrder::PAY_DEPOSIT) {
            return 'ОПЛАТА С ДЕПОЗИТА ГОСТЯ: ' . $money . ' — закрыть чек депозитом (свободно на депозите '
                . number_format($depositLeft, 0, '.', ' ') . ' ₫)';
        }
        return 'Оплата: ' . ($mode === GuestOrder::MODE_DELIVERY ? 'наличными курьеру ' : 'на кассе ') . $money;
    }

    /** The rest of the comment the manager and the kitchen read in Poster. */
    private function commentTail(PlaceOrderRequest $req, PricedCart $priced, GuestProfile $p, int $amount, int $fee, ?\DateTimeImmutable $at, ?\App\OnlineOrder\Domain\GeoPoint $point = null, ?TelegramUser $user = null): string
    {
        $money = static fn(int $v) => number_format($v, 0, '.', ' ') . ' ₫';
        $parts = [];
        // How to reach the guest: phone and Telegram (nick + id) for every order.
        $contact = array_filter([$p->phone !== '' ? 'Тел. ' . $p->phone : '', $user !== null ? TelegramContact::line($user) : '']);
        if ($contact) $parts[] = implode(' · ', $contact);
        if ($p->discountPct() > 0) {
            $parts[] = sprintf('Скидка гостя %s%% (%s) уже учтена в сумме: %s → %s',
                rtrim(rtrim(number_format($p->discountPct(), 2, '.', ''), '0'), '.'),
                $p->groupName !== '' && $p->groupDiscount >= $p->personalDiscount ? 'группа ' . $p->groupName : 'личная',
                $money($priced->totalVnd()), $money($amount));
        }
        if ($req->mode === GuestOrder::MODE_DELIVERY) {
            $parts[] = $this->rules !== null
                ? 'Доставка: ' . ($fee > 0 ? $money($fee) . ' (в сумме заказа)' : 'бесплатно')
                : 'Доставка: ' . ($fee > 0 ? $money($fee) . ' — гость платит курьеру' : 'стоимость уточнить с гостем');
            if ($point !== null) {
                // The courier navigates by these numbers, not by the text.
                $m = \App\Delivery\Domain\MapLinks::for($point->lat, $point->lng);
                $parts[] = 'ТОЧКА: ' . $m['text'] . ' ' . $m['google'];
            }
        } else {
            $parts[] = 'САМОВЫВОЗ';
        }
        if ($at !== null) $parts[] = 'КО ВРЕМЕНИ: ' . $at->format('d.m H:i');
        // Guest text goes on one line behind a label: a newline in it could
        // otherwise fake our own lines («ОПЛАЧЕНО…») for the cashier.
        if ($req->comment !== '') $parts[] = 'Гость: «' . self::guestText($req->comment, PlaceOrderRequest::MAX_COMMENT) . '»';
        foreach ($priced->lines as $l) {
            if ($l->line->comment !== '') $parts[] = $l->label . ' — гость: «' . self::guestText($l->line->comment, 200) . '»';
        }
        return implode("\n", $parts);
    }

    /** One line, no control characters, at most $max characters. */
    public static function guestText(string $text, int $max): string
    {
        $text = trim(preg_replace('/[\p{C}\s]+/u', ' ', $text) ?? '');
        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }

    private function log(string $msg, array $ctx): void
    {
        try { Logger::get()->error('[tma/order] ' . $msg, $ctx); }
        catch (\Throwable) { error_log('[tma/order] ' . $msg . ' ' . json_encode($ctx, JSON_UNESCAPED_UNICODE)); }
    }
}
