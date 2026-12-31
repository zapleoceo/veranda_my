<?php

declare(strict_types=1);

namespace App\Delivery\Http;

use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\OrderAppError;
use App\Delivery\Domain\PlaceOrderRequest;
use App\Delivery\Infrastructure\OrderAppConfig;
use App\Delivery\Services\GuestAccountService;
use App\Delivery\Services\GuestMenuService;
use App\Delivery\Services\OrderHistoryService;
use App\Delivery\Services\OrderPlacementService;
use App\Delivery\Services\OrderTrackingService;
use App\OnlineOrder\Domain\DeliveryAddress;
use App\OnlineOrder\Services\DeliveryQuoteService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * /order/api/* — thin endpoints over the Mini App services. Every route
 * sits behind {@see TelegramAuthMiddleware}; the Telegram user comes from
 * the verified initData, never from the body.
 */
final class OrderApiController
{
    public function __construct(
        private readonly GuestAccountService           $accounts,
        private readonly GuestMenuService              $menu,
        private readonly DeliveryQuoteService          $quotes,
        private readonly OrderPlacementService         $placement,
        private readonly OrderTrackingService          $tracking,
        private readonly OrderHistoryService           $history,
        private readonly GuestOrderRepositoryInterface $orders,
        private readonly OrderAppConfig                $config,
        private readonly ?\App\Delivery\Infrastructure\FileRateLimiter $limiter = null,
        private readonly ?\App\Delivery\Services\LocationService $locations = null,
        private readonly ?\App\Delivery\Services\PaymentConfirmationService $confirmations = null,
        private readonly ?\App\Delivery\Services\OrderIntake $intake = null,
        private readonly ?\App\Delivery\Services\DishStopService $dishStops = null,
    ) {}

    /** GET /order/api/session — who am I, my guest card, page settings. */
    public function session(Request $request, ResponseInterface $response): ResponseInterface
    {
        return Api::run($response, function () use ($request) {
            $user = Api::user($request);
            try {
                $profile = $this->accounts->profile($user);
            } catch (\Throwable $e) {
                throw new OrderAppError('poster_unavailable', 502, $e);
            }
            return [
                'user'     => ['id' => $user->id, 'first_name' => $user->firstName, 'language' => $user->languageCode],
                'profile'  => $profile?->toJson(),
                'settings' => $this->config->frontend(),
                // Orders on or off (cash shift, from 10:00, staff pause); a guest who
                // opens the app while off is counted as missed for the staff group.
                'intake'   => $this->intakeFor($user->id),
                'can_manage_delivery' => $this->managerLink($user->username),
            ];
        });
    }

    private function managerLink(string $username): bool
    {
        try { return $this->dishStops?->canTelegram($username) ?? false; }
        catch (\Throwable) { return false; } // Optional link must never break guest login.
    }

    private function intakeFor(int $tgUserId): ?array
    {
        if ($this->intake === null) return null;
        try {
            $s = $this->intake->frontend();
            if (!$s['open']) $this->intake->noteMissed($tgUserId);
            return $s;
        } catch (\Throwable) {
            return null;
        }
    }

    /** POST /order/api/contact {contact} — log in with the phone Telegram shared. */
    public function contact(Request $request, ResponseInterface $response): ResponseInterface
    {
        return Api::run($response, function () use ($request) {
            $signed = (string)(Api::body($request)['contact'] ?? '');
            if ($signed === '') throw new OrderAppError('contact_invalid');
            return ['profile' => $this->accounts->linkWithSignedContact(Api::user($request), $signed)->toJson()];
        });
    }

    /** GET /order/api/menu */
    public function menu(Request $request, ResponseInterface $response): ResponseInterface
    {
        return Api::run($response, function () {
            try {
                return $this->menu->view();
            } catch (\Throwable $e) {
                throw new OrderAppError('poster_unavailable', 502, $e);
            }
        });
    }

    /** POST /order/api/quote {address_id | address} — delivery fee preview. */
    public function quote(Request $request, ResponseInterface $response): ResponseInterface
    {
        return Api::run($response, function () use ($request) {
            // Each quote may geocode through Google (paid): 30 per 10 min per guest.
            if ($this->limiter !== null && !$this->limiter->hit('quote:' . Api::user($request)->id, 30, 600)) {
                throw new OrderAppError('throttled', 429);
            }
            $b = Api::body($request);
            $id = (int)($b['address_id'] ?? 0);
            if ($id > 0) {
                $profile = $this->accounts->profile(Api::user($request)) ?? throw new OrderAppError('login_required', 401);
                $address = ($profile->address($id) ?? throw new OrderAppError('address_unknown'))->toDeliveryAddress();
            } else {
                $address = DeliveryAddress::fromInput(is_array($b['address'] ?? null) ? $b['address'] : []);
                if (!$address->isValid()) throw new OrderAppError('address_invalid');
            }
            $address = $this->locations?->enrich($address) ?? $address;
            $q = $this->quotes->quoteFor($address);
            return ['quote' => $q['quote']->toJson(), 'point' => $q['point']?->toArray()];
        });
    }

    /** DELETE /order/api/addresses/{id} — hide a saved address from the guest's list. */
    public function removeAddress(Request $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return Api::run($response, function () use ($request, $args) {
            return ['profile' => $this->accounts->removeAddress(Api::user($request), (int)($args['id'] ?? 0))->toJson()];
        });
    }

    /**
     * POST /order/api/locate {lat, lng} | {link} — a delivery point from the
     * guest's current location or a pasted Google Maps link, with an address.
     */
    public function locate(Request $request, ResponseInterface $response): ResponseInterface
    {
        return Api::run($response, function () use ($request) {
            // Reverse geocoding and link expansion hit Google: 20 per 10 min per guest.
            if ($this->limiter !== null && !$this->limiter->hit('locate:' . Api::user($request)->id, 20, 600)) {
                throw new OrderAppError('throttled', 429);
            }
            $locations = $this->locations ?? throw new OrderAppError('unavailable', 503);
            $b = Api::body($request);
            $link = trim((string)($b['link'] ?? ''));
            $found = $link !== ''
                ? $locations->fromLink(mb_substr($link, 0, 2000))
                : (is_numeric($b['lat'] ?? null) && is_numeric($b['lng'] ?? null)
                    ? $locations->fromCoordinates((float)$b['lat'], (float)$b['lng'])
                    : throw new OrderAppError('location_invalid'));
            return ['location' => $found->toJson()];
        });
    }

    /** POST /order/api/orders — checkout. */
    public function create(Request $request, ResponseInterface $response): ResponseInterface
    {
        return Api::run($response, function () use ($request) {
            $now = Api::now();
            $order = $this->placement->place(
                Api::user($request), PlaceOrderRequest::fromInput(Api::body($request), requireExplicitTime: true), $now
            );
            [$stage, $progress, $load] = $this->tracking->evaluate($order, $now);
            return ['order' => $this->tracking->describe($order, $stage, $progress, $now, $load)];
        });
    }

    /** GET /order/api/orders/{id} — live tracking of one of my orders. */
    public function show(Request $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return Api::run($response, function () use ($request, $args) {
            $order = $this->ownOrder($request, (int)($args['id'] ?? 0));
            $now = Api::now();
            if ($this->confirmations !== null) $order = $this->confirmations->confirm($order, $now, false);
            return ['order' => $this->tracking->track($order, $now)];
        });
    }

    /**
     * POST /order/api/orders/{id}/check-payment — the guest says «I paid»:
     * fetch fresh transfers from SePay now instead of waiting for the cron.
     */
    public function checkPayment(Request $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return Api::run($response, function () use ($request, $args) {
            $order = $this->ownOrder($request, (int)($args['id'] ?? 0));
            $now = Api::now();
            // The SePay pull is shared by everyone: at most one per 15 s per guest.
            $pull = $this->limiter === null || $this->limiter->hit('paycheck:' . Api::user($request)->id, 1, 15);
            if ($this->confirmations !== null) $order = $this->confirmations->confirm($order, $now, $pull);
            return ['order' => $this->tracking->track($order, $now)];
        });
    }

    /**
     * POST /order/api/orders/{id}/cancel — the guest drops a QR order they
     * haven't paid (to change the cart or pay another way). Nothing reached
     * Poster yet. The client can start a new checkout with the returned items.
     */
    public function cancel(Request $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return Api::run($response, function () use ($request, $args) {
            $order = $this->ownOrder($request, (int)($args['id'] ?? 0));
            if ($order->state !== GuestOrder::STATE_AWAITING || $order->isPaid() || !$this->orders->markExpired($order->id)) {
                throw new OrderAppError('cannot_cancel', 409);
            }
            $this->orders->setNotifiedStage($order->id, \App\Delivery\Domain\OrderStage::CANCELED);
            $draft = $this->orders->draft($order->id) ?? [];
            $cart = array_values(array_filter(array_map(static fn($l) => is_array($l) ? [
                'product_id'     => (int)($l['product_id'] ?? 0),
                'count'          => (float)($l['count'] ?? 0),
                'modificator_id' => (int)($l['modificator_id'] ?? 0),
                'modifications'  => array_values((array)($l['modifications'] ?? [])),
                'comment'        => (string)($l['comment'] ?? ''),
            ] : null, (array)($draft['cart'] ?? [])), static fn($l) => $l !== null && $l['product_id'] > 0 && $l['count'] > 0));
            return ['ok' => true, 'cart' => $cart];
        });
    }

    /** GET /order/api/orders — current and past orders. */
    public function index(Request $request, ResponseInterface $response): ResponseInterface
    {
        return Api::run($response, function () use ($request) {
            $user = Api::user($request);
            $profile = null;
            try { $profile = $this->accounts->profile($user); } catch (\Throwable) {}
            return $this->history->forGuest($user, $profile, Api::now());
        });
    }

    /** POST /order/api/profile {name?, email?, birthday?} */
    public function profile(Request $request, ResponseInterface $response): ResponseInterface
    {
        return Api::run($response, function () use ($request) {
            $b = array_intersect_key(Api::body($request), array_flip(['name', 'email', 'birthday']));
            return ['profile' => $this->accounts->update(Api::user($request), $b)->toJson()];
        });
    }

    private function ownOrder(Request $request, int $id): GuestOrder
    {
        $order = $id > 0 ? $this->orders->find($id) : null;
        // Someone else's order answers exactly like a missing one.
        $visible = [GuestOrder::STATE_PLACED, GuestOrder::STATE_AWAITING, GuestOrder::STATE_EXPIRED];
        if ($order === null || $order->tgUserId !== Api::user($request)->id || !in_array($order->state, $visible, true)) {
            throw new OrderAppError('not_found', 404);
        }
        return $order;
    }
}
