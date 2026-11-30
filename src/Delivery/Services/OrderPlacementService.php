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

    public function place(TelegramUser $user, PlaceOrderRequest $req, \DateTimeImmutable $now): GuestOrder
    {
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
            $priced = $this->pricer->price($req->lines, $this->menu->liveCatalog());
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
        $tail = $this->commentTail($req, $priced, $profile, $amount, $feeVnd, $scheduledAt, $address?->point);
        // The order is attached to the card by client_id; the name on the
        // incoming order is only what the cashier reads, so it goes whole.
        $guestName = $profile->displayName() !== '' ? $profile->displayName() : $user->displayName();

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
        $incomingId = $this->writeToPoster($id, new IncomingOrderDraft(
            phone:            '',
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
     * The transfer for a prepaid order arrived: write it to Poster as
     * prepaid and tell everyone. Safe to call again: a failed write stays
     * «paid, not submitted» and the cron retries; a lost answer is found
     * again by the marker, so nothing is created twice.
     */
    public function submitPaid(GuestOrder $o): ?GuestOrder
    {
        if (!$o->isReadyToSubmit()) return null;
        $d = $this->orders->draft($o->id);
        if ($d === null) {
            $this->log('prepaid order has no draft', ['order' => $o->id]);
            return null;
        }
        $guestName = $this->accounts->card($o->clientId)?->displayName() ?? '';
        $address = is_array($d['address'] ?? null) ? DeliveryAddress::fromInput($d['address']) : null;

        $incomingId = $this->writeToPoster($o->id, new IncomingOrderDraft(
            phone:            '',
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
    private function commentTail(PlaceOrderRequest $req, PricedCart $priced, GuestProfile $p, int $amount, int $fee, ?\DateTimeImmutable $at, ?\App\OnlineOrder\Domain\GeoPoint $point = null): string
    {
        $money = static fn(int $v) => number_format($v, 0, '.', ' ') . ' ₫';
        $parts = [];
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
        if ($req->comment !== '') $parts[] = 'Гость: ' . $req->comment;
        foreach ($priced->lines as $l) {
            if ($l->line->comment !== '') $parts[] = $l->label . ': ' . $l->line->comment;
        }
        return implode("\n", $parts);
    }

    private function log(string $msg, array $ctx): void
    {
        try { Logger::get()->error('[tma/order] ' . $msg, $ctx); }
        catch (\Throwable) { error_log('[tma/order] ' . $msg . ' ' . json_encode($ctx, JSON_UNESCAPED_UNICODE)); }
    }
}
