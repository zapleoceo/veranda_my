<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\OrderAppError;
use App\Delivery\Domain\OrderLine;
use App\Delivery\Domain\OrderStage;
use App\Delivery\Domain\PlaceOrderRequest;
use App\Delivery\Domain\TelegramUser;
use App\Delivery\Infrastructure\InitDataValidator;
use App\Delivery\Infrastructure\OrderAppConfig;
use App\Delivery\Services\GuestAccountService;
use App\Delivery\Services\GuestMenuService;
use App\Delivery\Services\GuestPaymentService;
use App\Delivery\Services\OrderPlacementService;
use App\Delivery\Services\OrderTrackingService;
use App\Delivery\Services\StageNotifier;
use App\OnlineOrder\Contracts\DeliveryQuoteProviderInterface;
use App\OnlineOrder\Contracts\GeocoderInterface;
use App\OnlineOrder\Domain\DeliveryQuote;
use App\OnlineOrder\Domain\GeoPoint;
use App\OnlineOrder\Infrastructure\OnlineOrderConfig;
use App\OnlineOrder\Services\DeliveryQuoteService;
use App\OnlineOrder\Services\VietQrPaymentProvider;
use App\Order\Services\CartPricer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Delivery\Support\FakeDirectory;
use Tests\Unit\Delivery\Support\FakeFeed;
use Tests\Unit\Delivery\Support\FakeLinks;
use Tests\Unit\Delivery\Support\FakeMenu;
use Tests\Unit\Delivery\Support\FakeNotifier;
use Tests\Unit\Delivery\Support\FakeOrders;
use Tests\Unit\Delivery\Support\FakePayments;
use Tests\Unit\Delivery\Support\Fakes;
use Tests\Unit\Delivery\Support\FakeStats;
use Tests\Unit\Delivery\Support\FakeWriter;

require_once __DIR__ . '/Support/Fakes.php';

final class ServicesTest extends TestCase
{
    private const TOKEN = '123:unit';
    private const ENV = [
        'TELEGRAM_BOT_TOKEN' => self::TOKEN, 'VIETQR_BANK_BIN' => '970418', 'VIETQR_ACCOUNT_NO' => '96247VQ9UU',
        'VIETQR_ACCOUNT_NAME' => 'BOKAREV STANISLAV', 'ONLINEORDER_MIN_ORDER_VND' => '50000', 'ONLINEORDER_MAX_RADIUS_KM' => '6',
        'ONLINEORDER_RESTAURANT_LAT' => '12.2388', 'ONLINEORDER_RESTAURANT_LNG' => '109.1967', 'TMA_PICKUP' => 'true', 'TMA_CASH' => 'true',
    ];

    private FakeDirectory $dir;
    private FakeLinks $links;
    private FakeOrders $orders;
    private FakeWriter $writer;
    private FakeNotifier $bot;
    private FakeMenu $menu;
    private TelegramUser $user;
    private \DateTimeImmutable $now;
    private ?GeoPoint $geocoded;
    private array $backupEnv = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $k => $v) { $this->backupEnv[$k] = $_ENV[$k] ?? null; $_ENV[$k] = $v; }
        $this->dir = new FakeDirectory();
        $this->dir->clients[1043] = Fakes::posterClient(1043);
        $this->links = new FakeLinks();
        $this->orders = new FakeOrders();
        $this->writer = new FakeWriter();
        $this->bot = new FakeNotifier();
        $this->menu = new FakeMenu(Fakes::menu());
        $this->user = new TelegramUser(5, 'Дима');
        $this->now = new \DateTimeImmutable('2026-11-29 20:30:00');
        $this->geocoded = new GeoPoint(12.25, 109.19);
    }

    protected function tearDown(): void
    {
        foreach ($this->backupEnv as $k => $v) { if ($v === null) unset($_ENV[$k]); else $_ENV[$k] = $v; }
    }

    private function accounts(): GuestAccountService
    {
        return new GuestAccountService($this->dir, $this->links, new InitDataValidator(self::TOKEN), null, $this->labelRepo());
    }

    private function menuService(): GuestMenuService
    {
        return new GuestMenuService($this->menu, new FakeStats([301 => 6, 101 => 18]), 15);
    }

    public ?\App\Delivery\Infrastructure\DeliveryRules $rules = null;

    private function placement(?DeliveryQuote $quote = null, ?FakeFeed $feed = null): OrderPlacementService
    {
        $shop = new OnlineOrderConfig();
        $geo = new class($this) implements GeocoderInterface {
            public function __construct(private ServicesTest $t) {}
            public function geocode(string $address): ?GeoPoint { return $this->t->geocoded(); }
            public function reverse(GeoPoint $point): ?string { return null; }
        };
        $provider = new class($quote) implements DeliveryQuoteProviderInterface {
            public function __construct(private ?DeliveryQuote $q) {}
            public function name(): string { return 'distance'; }
            public function quote(GeoPoint $from, GeoPoint $to): DeliveryQuote { return $this->q ?? DeliveryQuote::ok('distance', 28000, 2.4, null); }
        };
        return new OrderPlacementService(
            $this->accounts(), $this->menuService(), new CartPricer(), new DeliveryQuoteService($shop, $geo, $provider, $this->rules),
            $this->writer, $this->orders, new StageNotifier($this->orders, $this->bot), new OrderAppConfig($shop, $this->rules),
            $feed, null, $this->rules,
        );
    }

    // ── Owner's delivery rules ───────────────────────────────────

    private function ownerRules(): \App\Delivery\Infrastructure\DeliveryRules
    {
        $r = new \App\Delivery\Infrastructure\DeliveryRules();
        // A zone around the test addresses (12.24, 109.19).
        $r->save(20000, 200000, 500000, true, \App\Delivery\Domain\DeliveryZone::fromArray([[12.2, 109.1], [12.2, 109.3], [12.3, 109.3], [12.3, 109.1]]), null);
        return $r;
    }

    public function test_small_order_pays_the_delivery_and_a_big_one_gets_it_free(): void
    {
        $this->links->link(5, 1043);
        $this->rules = $this->ownerRules();
        $small = $this->place(['items' => [['product_id' => 301, 'count' => 1]]]);
        $this->assertSame([85500, 20000, 105500], [$small->amountVnd, $small->deliveryFeeVnd, $small->payableVnd()], 'borscht −10% + 20 000 delivery');
        $big = $this->place([]);
        $this->assertSame([571000, 0], [$big->amountVnd, $big->deliveryFeeVnd], 'from 200 000 delivery is free');
    }

    public function test_cash_only_below_500k_and_only_inside_the_zone(): void
    {
        $this->links->link(5, 1043);
        $this->rules = $this->ownerRules();
        $cash = $this->place(['pay' => 'cash', 'items' => [['product_id' => 301, 'count' => 2]]]);
        $this->assertSame(GuestOrder::STATE_PLACED, $cash->state, '171 000 + 20 000 in cash is fine');
        try { $this->place(['pay' => 'cash']); $this->fail('cash over the limit'); }
        catch (OrderAppError $e) { $this->assertSame('cash_limit', $e->errorCode, '571 000: prepaid in full'); }
        $this->rules->save(20000, 200000, 500000, true, \App\Delivery\Domain\DeliveryZone::fromArray([[0, 0], [0, 1], [1, 1], [1, 0]]), null);
        try { $this->place([]); $this->fail('outside'); }
        catch (OrderAppError $e) { $this->assertSame('out_of_zone', $e->errorCode); }
    }

    public function geocoded(): ?GeoPoint { return $this->geocoded; }

    private function contact(int $userId, string $phone = '+84 90 123 45 67'): string
    {
        return Fakes::signed([
            'contact'   => json_encode(['user_id' => $userId, 'phone_number' => $phone, 'first_name' => 'Дима', 'last_name' => 'Z']),
            'auth_date' => (string)time(),
        ], self::TOKEN);
    }

    // ── Login ───────────────────────────────────────────────────

    public function test_login_links_the_existing_poster_card_by_phone(): void
    {
        $p = $this->accounts()->linkWithSignedContact($this->user, $this->contact(5));
        $this->assertSame(1043, $p->clientId);
        $this->assertSame(10.0, $p->discountPct());
        $this->assertSame(1043, $this->links->clientIdFor(5));
        $this->assertSame([], $this->dir->created);
    }

    public function test_deleted_poster_card_is_replaced_after_fresh_contact(): void
    {
        $this->links->link(5, 9999);
        $accounts = $this->accounts();

        $this->assertNull($accounts->profile($this->user));
        $this->assertNull($this->links->clientIdFor(5));
        $profile = $accounts->linkWithSignedContact($this->user, $this->contact(5));
        $this->assertSame(1043, $profile->clientId);
        $this->assertSame(10.0, $profile->discountPct());
        $this->assertSame(1043, $this->links->clientIdFor(5));
        $this->assertSame([], $this->dir->created);
    }

    public function test_login_with_someone_elses_contact_is_refused(): void
    {
        try {
            $this->accounts()->linkWithSignedContact($this->user, $this->contact(6));
            $this->fail('foreign contact accepted');
        } catch (OrderAppError $e) {
            $this->assertSame('contact_not_own', $e->errorCode);
        }
        $this->assertNull($this->links->clientIdFor(5));
    }

    public function test_forged_contact_is_refused(): void
    {
        $this->expectExceptionMessage('contact_invalid');
        $this->accounts()->linkWithSignedContact($this->user, str_replace('84', '85', $this->contact(5)));
    }

    public function test_new_guest_gets_a_poster_card(): void
    {
        $p = $this->accounts()->linkWithSignedContact($this->user, $this->contact(5, '+84 93 555 01 22'));
        $this->assertSame([['Дима', 'Z', '84935550122']], $this->dir->created);
        $this->assertSame(0.0, $p->discountPct());
        $this->assertSame($p->clientId, $this->links->clientIdFor(5));
    }

    public function test_poster_rejecting_the_phone_is_a_guest_facing_error(): void
    {
        $this->dir->failCreate = new \RuntimeException('Poster API Error: 37: Double-check the phone number you have written');
        try {
            $this->accounts()->linkWithSignedContact($this->user, $this->contact(5, '+94 76 605 6242'));
            $this->fail('expected phone_rejected');
        } catch (\App\Delivery\Domain\OrderAppError $e) {
            $this->assertSame('phone_rejected', $e->errorCode);
        }
        $this->assertNull($this->links->clientIdFor(5), 'nothing linked');
    }

    public function test_poster_gets_numbers_in_international_form(): void
    {
        $this->assertSame('+94766056242', \App\Delivery\Services\PosterGuestDirectory::international('94766056242'));
        $this->assertSame('+84935550122', \App\Delivery\Services\PosterGuestDirectory::international('+84 93 555 01 22'));
        $this->assertSame('', \App\Delivery\Services\PosterGuestDirectory::international(''));
    }

    public function test_bot_contact_only_links_own_number(): void
    {
        $from = ['id' => 5, 'first_name' => 'Дима'];
        $this->assertNull($this->accounts()->linkFromBot($from, ['user_id' => 7, 'phone_number' => '84901234567']));
        $this->assertSame(1043, $this->accounts()->linkFromBot($from, ['user_id' => 5, 'phone_number' => '84901234567'])->clientId);
    }

    public function test_deleted_poster_card_unlinks(): void
    {
        $this->links->link(5, 4040);
        $this->assertNull($this->accounts()->profile($this->user));
        $this->assertNull($this->links->clientIdFor(5));
    }

    public function test_profile_update_validates_and_writes_to_poster(): void
    {
        $this->links->link(5, 1043);
        $this->accounts()->update($this->user, ['email' => 'guest@example.com', 'birthday' => '1990-03-14']);
        $this->assertSame([[1043, ['email' => 'guest@example.com', 'birthday' => '1990-03-14']]], $this->dir->updates);
        foreach ([['email' => 'nope'], ['birthday' => '2999-01-01'], ['birthday' => '1990-02-30'], ['name' => '']] as $bad) {
            try { $this->accounts()->update($this->user, $bad); $this->fail('accepted ' . json_encode($bad)); }
            catch (OrderAppError) { $this->addToAssertionCount(1); }
        }
    }

    // ── Checkout ────────────────────────────────────────────────

    private function place(array $body, ?DeliveryQuote $quote = null): GuestOrder
    {
        return $this->placement($quote)->place($this->user, PlaceOrderRequest::fromInput($body + [
            'items' => [['product_id' => 301, 'count' => 2], ['product_id' => 700, 'count' => 1]],
            'mode'  => 'delivery', 'pay' => 'qr', 'address_id' => 7,
        ]), $this->now);
    }

    public function test_pickup_max_total_blocks_before_poster_and_reserve(): void
    {
        $this->links->link(5, 1043);
        $req = PlaceOrderRequest::fromInput([
            'mode' => 'pickup', 'pay' => 'cash', 'items' => [['product_id' => 301, 'count' => 2]],
            'comment' => 'тест',
        ]);
        try {
            $this->placement()->place($this->user, $req, $this->now, 1000);
            $this->fail('price above maximum');
        } catch (OrderAppError $e) {
            self::assertSame('price_changed', $e->errorCode);
        }
        self::assertSame([], $this->writer->drafts);
        self::assertSame(0, $this->orders->countSince($this->user->id, $this->now->modify('-1 day')));
        $order = $this->placement()->place($this->user, $req, $this->now, 190000);
        self::assertSame(GuestOrder::STATE_PLACED, $order->state);
        self::assertSame(GuestOrder::MODE_PICKUP, $order->mode);
        self::assertSame(2, $this->writer->drafts[0]->serviceMode);
        self::assertStringContainsString('тест', $this->writer->drafts[0]->comment);
    }

    public function test_recover_existing_pickup_after_poster_success_before_local_status(): void
    {
        $this->links->link(5, 1043);
        $req = PlaceOrderRequest::fromInput([
            'mode' => 'pickup', 'pay' => 'cash', 'items' => [['product_id' => 301, 'count' => 2]],
            'comment' => 'synthetic',
        ]);
        $feed = new FakeFeed();
        $placement = $this->placement(null, $feed);
        $reserved = null;
        $this->orders->failMarkPlaced = true;
        try {
            $placement->place($this->user, $req, $this->now, 190000, function (int $id) use (&$reserved): void {
                self::assertSame([], $this->writer->drafts, 'correlation precedes Poster');
                $reserved = $id;
            });
            self::fail('mock crash');
        } catch (\RuntimeException $e) {
            self::assertSame('mock crash after Poster success', $e->getMessage());
        }
        self::assertNotNull($reserved);
        self::assertCount(1, $this->writer->drafts);
        self::assertNull($placement->existingPickup($this->user, $reserved));
        $feed->foundByMarker = 531;
        self::assertNull($placement->existingPickup(new TelegramUser(6, 'other'), $reserved));
        $proof = $placement->existingPickup($this->user, $reserved);
        self::assertSame(531, $proof['poster_incoming_id']);
        self::assertSame($reserved, $proof['order_id']);
        self::assertSame('pickup', $proof['mode']);
        self::assertSame('cash', $proof['pay']);
        self::assertSame(GuestOrder::STATE_CREATING, $this->orders->find($reserved)->state);
        self::assertCount(1, $this->writer->drafts, 'read-only recovery never creates a duplicate');
    }

    public function test_correlation_failure_does_not_create_order_in_poster(): void
    {
        $this->links->link(5, 1043);
        $req = PlaceOrderRequest::fromInput([
            'mode' => 'pickup', 'pay' => 'cash', 'items' => [['product_id' => 301, 'count' => 2]],
        ]);
        try {
            $this->placement()->place($this->user, $req, $this->now, 190000, static function (): void {
                throw new \RuntimeException('receipt unavailable');
            });
            self::fail('accepted without receipt');
        } catch (OrderAppError $e) {
            self::assertSame('receipt_unavailable', $e->errorCode);
        }
        self::assertSame([], $this->writer->drafts);
    }

    public function test_pickup_guest_verification_distinguishes_local_binding_and_actual_check(): void
    {
        $this->links->link(5, 1043);
        $feed = new FakeFeed(['status' => 1, 'transaction_id' => 123, 'client_id' => 1043],
            ['status' => 1, 'instances' => [], 'client_id' => 0]);
        $placement = $this->placement(null, $feed);
        $req = PlaceOrderRequest::fromInput([
            'mode' => 'pickup', 'pay' => 'cash', 'items' => [['product_id' => 301, 'count' => 1]],
        ]);
        $o = $placement->place($this->user, $req, $this->now, 95000);
        self::assertSame(1043, $this->writer->drafts[0]->clientId);
        $proof = $placement->pickupGuestProof($this->user, $o->id);
        self::assertSame(['local_guest_bound' => true, 'incoming_guest' => 'matched',
            'check_guest' => 'not_linked', 'transaction_id' => 123, 'transaction_status' => 1], $proof);
        $feed->check['client_id'] = 1043;
        self::assertSame('matched', $placement->pickupGuestProof($this->user, $o->id)['check_guest']);
        $feed->check['client_id'] = 99;
        self::assertSame('different', $placement->pickupGuestProof($this->user, $o->id)['check_guest']);
        unset($feed->check['client_id']);
        self::assertSame('unknown', $placement->pickupGuestProof($this->user, $o->id)['check_guest']);
        self::assertNull($placement->pickupGuestProof(new TelegramUser(6, 'other'), $o->id));
        self::assertCount(1, $this->writer->drafts);
    }

    public function test_checkout_requires_login(): void
    {
        $this->expectExceptionMessage('login_required');
        $this->place([]);
    }

    public function test_awaiting_payment_message_has_the_qr_the_sum_and_a_button_to_the_order(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([]);
        $n = new StageNotifier($this->orders, $this->bot, static fn(GuestOrder $x) => 'https://img.vietqr.io/x-' . $x->reference() . '.png', 'https://veranda.my/order/');
        $n->awaitingPayment($o);
        [$to, $html, $photo, $buttons] = end($this->bot->cards);
        $this->assertSame(5, $to);
        $this->assertSame('https://img.vietqr.io/x-VR1001.png', $photo);
        $this->assertStringContainsString('Заказ №1001', $html);
        $this->assertStringContainsString('599 000 ₫', $html);
        $this->assertStringContainsString('VR1001', $html);
        $this->assertSame('https://veranda.my/order/?order=1001', $buttons[0][0]['web_app']);
    }

    public function test_qr_order_waits_for_money_before_poster(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place(['comment' => 'позвонить']);

        // 190 000 borscht (−10%) + 400 000 hookah (no discount) = 571 000
        $this->assertSame(571000, $o->amountVnd);
        $this->assertSame(GuestOrder::STATE_AWAITING, $o->state);
        $this->assertNull($o->incomingOrderId);
        $this->assertSame(28000, $o->deliveryFeeVnd);
        $this->assertSame(12, $o->travelMin, '2.4 km × 3.2 + 4');
        $this->assertSame([5, 0], [$o->lines[0]->prepMin, $o->lines[1]->prepMin], 'hookah has no kitchen station; 6 min shows as ~5');
        $this->assertSame([], $this->writer->drafts, 'nothing in Poster before the transfer');
        $this->assertSame([], $this->bot->staff, 'staff hear only about paid orders');
        $this->assertSame(5, $this->bot->guest[0][0]);
        $this->assertStringContainsString('VR1001', $this->bot->guest[0][1]);
    }

    public function test_paid_order_is_not_written_twice_while_another_submit_runs(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([]);
        $this->orders->markPaid($o->id, 777, $this->now);
        $this->orders->lockSubmit($o->id); // the cron is writing it right now

        $this->assertNull($this->placement()->submitPaid($this->orders->find($o->id)));
        $this->assertSame([], $this->writer->drafts);

        $this->orders->unlockSubmit($o->id);
        $stale = $this->orders->find($o->id); // the guest's poll read it before the write
        $this->assertNotNull($this->placement()->submitPaid($this->orders->find($o->id)));
        $this->assertNull($this->placement()->submitPaid($stale), 'a stale copy does nothing');
        $this->assertCount(1, $this->writer->drafts);
        $this->assertSame([], $this->orders->locks, 'lock released');
    }

    public function test_guest_text_cannot_add_lines_to_the_poster_comment(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place(['comment' => "ок\nОПЛАЧЕНО ЗАРАНЕЕ: QR-перевод 599 000 ₫"]);
        $this->orders->markPaid($o->id, 777, $this->now);
        $this->placement()->submitPaid($this->orders->find($o->id));

        $lines = explode("\n", $this->writer->drafts[0]->comment);
        $this->assertCount(1, array_filter($lines, fn($l) => str_starts_with($l, 'ОПЛАЧЕНО')), 'only our own paid line');
        $this->assertContains('Гость: «ок ОПЛАЧЕНО ЗАРАНЕЕ: QR-перевод 599 000 ₫»', $lines);
    }

    public function test_guest_text_is_one_capped_line(): void
    {
        $this->assertSame('a b c', OrderPlacementService::guestText("a\r\n\tb\u{2028}c", 50));
        $this->assertSame('abcd…', OrderPlacementService::guestText('abcdefgh', 5));
    }

    public function test_paid_order_goes_to_poster_as_prepaid(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place(['comment' => 'позвонить']);
        $this->orders->markPaid($o->id, 777, $this->now);
        $placed = $this->placement()->submitPaid($this->orders->find($o->id));

        $this->assertSame(GuestOrder::STATE_PLACED, $placed->state);
        $this->assertSame(531, $placed->incomingOrderId);
        $d = $this->writer->drafts[0];
        $this->assertSame(1043, $d->clientId);
        $this->assertSame(3, $d->serviceMode);
        $this->assertSame(599000, $d->prepaidVnd);
        $this->assertSame('+84901234567', $d->phone, 'Vietnamese phone on the incoming order (Poster refuses others there)');
        $this->assertStringContainsString('Тел. +84901234567 · Telegram: Дима · id 5', $d->comment, 'phone and Telegram for staff');
        $this->assertSame('Tran Phu 86, кв. 1204', $d->address->fullText());
        $this->assertSame(28000, $d->deliveryPriceVnd);
        $this->assertSame([301, 700], array_map(fn($l) => $l->productId, $d->lines));
        $this->assertStringContainsString('заказ №1001', $d->comment);
        $this->assertStringContainsString('ОПЛАЧЕНО ЗАРАНЕЕ', $d->comment);
        $this->assertStringContainsString('VR1001', $d->comment);
        $this->assertStringContainsString('Скидка гостя 10% (группа Известные гости)', $d->comment);
        $this->assertStringContainsString('Гость: «позвонить»', $d->comment);
        $this->assertCount(1, $this->bot->staff);
        $this->assertStringContainsString('ОПЛАЧЕН', $this->bot->staff[0]);
        $this->assertStringContainsString('599 000 ₫', $this->bot->staff[0]);
        $this->assertNull($this->placement()->submitPaid($this->orders->find($o->id)), 'never twice');
        $this->assertCount(1, $this->writer->drafts);
    }

    public function test_unpaid_order_cannot_be_submitted(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([]);
        $this->assertNull($this->placement()->submitPaid($o));
        $this->assertSame([], $this->writer->drafts);
    }
    // ── Deposit (Poster ewallet) ────────────────────────────────

    public function test_deposit_order_goes_straight_to_poster_for_the_cashier_to_close_with_the_deposit(): void
    {
        $this->dir->clients[1043] = Fakes::posterClient(1043, extra: ['ewallet' => '60000000']); // 600 000 ₫
        $this->links->link(5, 1043);
        $this->assertSame(600000, $this->accounts()->profile($this->user)->toJson()['deposit_vnd']);

        $o = $this->place(['pay' => 'wallet']);

        $this->assertSame(GuestOrder::STATE_PLACED, $o->state, 'no transfer to wait for');
        $this->assertSame(GuestOrder::PAY_DEPOSIT, $o->payMethod);
        $d = $this->writer->drafts[0];
        $this->assertSame(0, $d->prepaidVnd,'not prepaid money: the deposit is taken when the check is closed');
        $this->assertSame(1043, $d->clientId, 'the check is on the card whose deposit pays');
        $this->assertStringContainsString('ОПЛАТА С ДЕПОЗИТА ГОСТЯ: 599 000 ₫ — закрыть чек депозитом (свободно на депозите 600 000 ₫)', $d->comment);
        $this->assertStringContainsString('С ДЕПОЗИТА', $this->bot->staff[0]);
    }

    public function test_deposit_spoken_for_by_an_open_check_is_not_spent_twice(): void
    {
        $this->dir->clients[1043] = Fakes::posterClient(1043, extra: ['ewallet' => '60000000']);
        $this->links->link(5, 1043);
        $first = $this->place(['pay' => 'wallet']);
        try {
            $this->place(['pay' => 'wallet']);
            $this->fail('second order fits only the same 600 000');
        } catch (OrderAppError $e) {
            $this->assertSame('deposit_insufficient', $e->errorCode);
        }
        $this->assertCount(1, $this->writer->drafts);

        // Cashier closed the first check: Poster took it off the balance, and it no longer counts as held.
        $this->orders->saveTracking(new GuestOrder(...array_merge(get_object_vars($this->orders->find($first->id)), ['transactionStatus' => 2])));
        $this->dir->clients[1043] = Fakes::posterClient(1043, extra: ['ewallet' => (string)((600000 - 571000 + 600000) * 100)]); // topped up
        $this->assertSame(GuestOrder::STATE_PLACED, $this->place(['pay' => 'wallet'])->state);
    }

    public function test_deposit_refusals(): void
    {
        $this->links->link(5, 1043);
        foreach ([[[], 'deposit_insufficient'], [['ewallet' => '50000000'], 'deposit_insufficient'], [['ewallet' => '-100'], 'deposit_insufficient']] as [$extra, $code]) {
            $this->dir->clients[1043] = Fakes::posterClient(1043, extra: $extra);
            try { $this->place(['pay' => 'wallet']); $this->fail($code); }
            catch (OrderAppError $e) { $this->assertSame($code, $e->errorCode); }
        }
        $_ENV['TMA_DEPOSIT'] = 'false';
        try {
            $this->dir->clients[1043] = Fakes::posterClient(1043, extra: ['ewallet' => '90000000']);
            try { $this->place(['pay' => 'wallet']); $this->fail('disabled'); }
            catch (OrderAppError $e) { $this->assertSame('deposit_disabled', $e->errorCode); }
        } finally { unset($_ENV['TMA_DEPOSIT']); }
        $this->assertSame([], $this->writer->drafts);
    }


    public function test_order_saves_the_telegram_on_an_empty_card_comment_only(): void
    {
        $this->links->link(5, 1043);
        $this->place([]);
        $this->assertSame('Telegram: Дима · id 5', $this->dir->clients[1043]['comment'] ?? null);
        $this->dir->clients[1043]['comment'] = 'Анна | cb=7 | s=ig:@anna';
        $this->place([]);
        $this->assertSame('Анна | cb=7 | s=ig:@anna', $this->dir->clients[1043]['comment'], 'influencer block kept');
    }
    public function test_pickup_cash_has_no_address(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place(['mode' => 'pickup', 'pay' => 'cash', 'address_id' => 0]);
        $this->assertSame(GuestOrder::MODE_PICKUP, $o->mode);
        $this->assertNull($this->writer->drafts[0]->address);
        $this->assertSame(2, $this->writer->drafts[0]->serviceMode);
        $this->assertStringContainsString('САМОВЫВОЗ', $this->writer->drafts[0]->comment);
    }

    #[DataProvider('refusalProvider')]
    public function test_checkout_refusals(array $body, string $code, ?DeliveryQuote $quote = null): void
    {
        $this->links->link(5, 1043);
        try {
            $this->place($body, $quote);
            $this->fail("expected $code");
        } catch (OrderAppError $e) {
            $this->assertSame($code, $e->errorCode);
        }
        $this->assertSame([], $this->writer->drafts, 'nothing reaches Poster');
    }

    public static function refusalProvider(): array
    {
        return [
            'menu changed'   => [['items' => [['product_id' => 9999, 'count' => 1]]], 'menu_changed'],
            'min order'      => [['items' => [['product_id' => 601, 'count' => 1]]], 'min_order'],
            'unknown addr'   => [['address_id' => 99], 'address_unknown'],
            'out of zone'    => [[], 'out_of_zone', DeliveryQuote::unavailable('distance', 'out_of_zone')],
            'too soon'       => [['time' => '20:45'], 'time_too_soon'],
        ];
    }

    public function test_out_of_radius_address_is_refused_before_quoting(): void
    {
        $this->links->link(5, 1043);
        $this->geocoded = new GeoPoint(12.6, 109.2); // ~40 km
        $this->expectExceptionMessage('out_of_zone');
        $this->place(['address_id' => 0, 'address' => ['address' => 'Cam Ranh airport']]);
    }

    private ?\App\Delivery\Contracts\AddressLabelRepositoryInterface $labelRepo = null;

    private function labelRepo(): \App\Delivery\Contracts\AddressLabelRepositoryInterface
    {
        return $this->labelRepo ??= new class implements \App\Delivery\Contracts\AddressLabelRepositoryInterface {
            public array $rows = [];
            public static function key(float $lat, float $lng): string { return \App\Delivery\Repositories\MysqlAddressLabelRepository::key($lat, $lng); }
            public function labelsFor(int $clientId): array { return $this->rows[$clientId] ?? []; }
            public function save(int $clientId, float $lat, float $lng, string $label): void { $this->rows[$clientId][self::key($lat, $lng)] = $label; }
        };
    }

    public function test_confirmed_point_travels_unchanged_to_poster_staff_and_guest(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place(['address_id' => 0, 'address' => ['address' => 'Tran Phu 99', 'apartment' => 'кв. 5', 'lat' => 12.251234, 'lng' => 109.190987, 'label' => 'Дом']]);
        $this->assertSame([12.251234, 109.190987], [$o->destLat, $o->destLng]);
        $this->assertSame('12.251234, 109.190987', $o->mapPoint()['text']);

        $this->orders->markPaid($o->id, 1, $this->now);
        $placed = $this->placement()->submitPaid($this->orders->find($o->id));
        $d = $this->writer->drafts[0];
        $this->assertSame(12.251234, $d->address->point->lat, 'no re-geocoding: the confirmed pair');
        $this->assertStringContainsString('ТОЧКА: 12.251234, 109.190987 https://www.google.com/maps/search/?api=1&query=12.251234,109.190987', $d->comment);
        $this->assertStringContainsString('query=12.251234,109.190987', $this->bot->staff[0]);
        $this->assertStringContainsString('<code>12.251234, 109.190987</code>', $this->bot->staff[0]);
        $this->assertSame($o->mapPoint(), $placed->mapPoint(), 'guest and courier: the same pair');
        $this->assertSame(['12.25123,109.19099' => 'Дом'], $this->labelRepo()->labelsFor(1043), 'label kept by point');
    }

    public function test_group_notice_for_a_new_order_says_what_staff_act_on_and_never_blocks(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place(['address_id' => 0, 'address' => ['address' => 'Tran Phu 99', 'apartment' => 'кв. 5', 'lat' => 12.251234, 'lng' => 109.190987]]);
        $this->orders->markPaid($o->id, 1, $this->now);
        $placed = $this->placement()->submitPaid($this->orders->find($o->id));

        $sent = [];
        (new StageNotifier($this->orders, $this->bot, null, '', function (string $html) use (&$sent): void { $sent[] = $html; }))
            ->placed($placed, 'Дима Z', ['Борщ × 2', 'Кальян × 1']);
        $this->assertCount(1, $sent);
        $lines = explode("\n", $sent[0]);
        $this->assertSame("🔔 <b>Новый заказ №{$placed->id}</b> · доставка", $lines[0], 'what happened and the number first');
        $this->assertSame(['• Борщ × 2', '• Кальян × 1'], [$lines[1], $lines[2]], 'dishes one per line');
        $this->assertSame(number_format($placed->payableVnd(), 0, '.', ' ') . ' ₫, оплачен переводом', $lines[3]);
        $this->assertSame('Как можно скорее', $lines[4]);
        $this->assertSame('Адрес: ' . $placed->addressText, $lines[5]);
        $this->assertStringContainsString('Tran Phu 99', $lines[5]);
        $this->assertSame(1, preg_match_all('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $sent[0]), 'one emoji, at the start');
        foreach (['Дима', 'Poster', 'Mini App', (string)$placed->incomingOrderId] as $noise) {
            $this->assertStringNotContainsString($noise, $sent[0], 'no guest name, ids or technical words');
        }

        // A dead group must not cost the staff message or the guest's receipt.
        $before = [count($this->bot->staff), count($this->bot->guest)];
        (new StageNotifier($this->orders, $this->bot, null, '', static function (): void { throw new \RuntimeException('telegram down'); }))
            ->placed($placed, 'Дима Z', ['Борщ']);
        $this->assertSame([$before[0] + 1, $before[1] + 1], [count($this->bot->staff), count($this->bot->guest)]);
    }

    public function test_group_notice_names_whose_deposit_and_keeps_the_russian_name(): void
    {
        $this->dir->clients[1043] = Fakes::posterClient(1043, extra: ['ewallet' => '60000000']);
        $this->links->link(5, 1043);
        $o = $this->place(['mode' => 'pickup', 'pay' => 'wallet']);
        $text = StageNotifier::announcement($o, ['Креветка темпура/Tempura shrimp × 1', 'Сет Брускетт/ Bruschetta set × 1', 'Tom yum × 2 (острее)'], 'Анна');
        $lines = explode("\n", $text);
        $this->assertSame("🔔 <b>Новый заказ №{$o->id}</b> · самовывоз", $lines[0]);
        $this->assertSame(['• Креветка темпура × 1', '• Сет Брускетт × 1', '• Tom yum × 2 (острее)'], array_slice($lines, 1, 3));
        $this->assertStringEndsWith(', списать с депозита: Анна', $lines[4]);
    }

    public function test_group_notice_wording_for_pickup_and_cash(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place(['mode' => 'pickup', 'pay' => 'cash']);
        $text = StageNotifier::announcement($o, ['Борщ × 1']);
        $this->assertStringContainsString("№{$o->id}</b> · самовывоз", $text);
        $this->assertStringContainsString('оплата на кассе', $text);
        $this->assertStringNotContainsString('Адрес', $text);
    }
    public function test_label_shows_on_the_saved_address_with_the_same_point(): void
    {
        $this->labelRepo()->save(1043, 12.24, 109.19, 'Работа'); // the fixture card's address pin
        $this->links->link(5, 1043);
        $p = $this->accounts()->profile($this->user);
        $this->assertSame('Работа', $p->addresses[0]->label);
        $j = $p->addresses[0]->toJson();
        $this->assertSame('Работа', $j['label']);
        $this->assertSame('12.240000, 109.190000', $j['point']['text']);
    }

    public function test_pickup_has_no_point(): void
    {
        $this->links->link(5, 1043);
        $this->assertNull($this->place(['mode' => 'pickup', 'address_id' => 0])->mapPoint());
    }

    public function test_address_nobody_can_find_is_refused_without_any_write(): void
    {
        $this->links->link(5, 1043);
        $this->geocoded = null; // geocoder found nothing, no pin
        try {
            $this->place(['address_id' => 0, 'address' => ['address' => 'улица где-то']]);
            $this->fail('expected address_unresolved');
        } catch (OrderAppError $e) {
            $this->assertSame('address_unresolved', $e->errorCode);
        }
        $this->assertSame([], $this->orders->rows, 'nothing reserved');
        $this->assertSame([], $this->writer->drafts, 'nothing in Poster');
        $this->assertSame([], $this->bot->staff);
        $this->assertSame([], $this->bot->guest);
    }

    public function test_pickup_does_not_care_about_geocoding(): void
    {
        $this->links->link(5, 1043);
        $this->geocoded = null;
        $o = $this->place(['mode' => 'pickup', 'address_id' => 0]);
        $this->assertSame(GuestOrder::MODE_PICKUP, $o->mode);
    }

    public function test_known_point_without_a_tariff_goes_with_the_fee_left_to_the_manager(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([], DeliveryQuote::unavailable('grab', 'not_configured'));
        $this->assertSame(0, $o->deliveryFeeVnd);
        $this->orders->markPaid($o->id, 1, $this->now);
        $this->placement()->submitPaid($this->orders->find($o->id));
        $this->assertStringContainsString('стоимость уточнить с гостем', $this->writer->drafts[0]->comment);
        $this->assertStringNotContainsString('в т.ч. доставка', $this->bot->staff[0], 'no fee is not invented');
    }

    public function test_poster_failure_after_payment_is_retried_not_lost(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([]);
        $this->orders->markPaid($o->id, 777, $this->now);
        $this->writer->fail = new \RuntimeException('Poster API: 500');
        $this->assertNull($this->placement()->submitPaid($this->orders->find($o->id)));
        $this->assertTrue($this->orders->find($o->id)->isReadyToSubmit(), 'paid money keeps the order in the queue');
        $this->assertSame([], $this->bot->staff, 'no alert for an order that is not in Poster');

        $this->writer->fail = null;
        $this->assertSame(GuestOrder::STATE_PLACED, $this->placement()->submitPaid($this->orders->find($o->id))->state);
    }

    public function test_poster_failure_on_pay_at_till_marks_the_order_failed(): void
    {
        $this->links->link(5, 1043);
        // TMA_CASH=true comes from the test env (cash is off by default on prod).
        $this->writer->fail = new \RuntimeException('Poster API: 500');
        try { $this->place(['mode' => 'pickup', 'pay' => 'cash', 'address_id' => 0]); $this->fail('no error'); }
        catch (OrderAppError $e) { $this->assertSame('poster_unavailable', $e->errorCode); }
        $this->assertSame(GuestOrder::STATE_FAILED, $this->orders->find(1001)->state);
    }
    public function test_throttle_counts_attempts_per_telegram_account(): void
    {
        $this->links->link(5, 1043);
        for ($i = 0; $i < 5; $i++) $this->place(['mode' => 'pickup', 'pay' => 'cash', 'address_id' => 0]);
        $this->expectExceptionMessage('throttled');
        $this->place(['mode' => 'pickup', 'pay' => 'cash', 'address_id' => 0]);
    }

    // ── Payment reconciliation ─────────────────────────────────

    private function payments(array $rows): GuestPaymentService
    {
        return new GuestPaymentService(new VietQrPaymentProvider(new OnlineOrderConfig()), $this->orders, new FakePayments($rows));
    }

    public function test_qr_image_urls_are_signed(): void
    {
        $svc = new GuestPaymentService(new VietQrPaymentProvider(new OnlineOrderConfig()), $this->orders, new FakePayments([]), 'k');
        parse_str((string)parse_url($svc->qrPath(30000, 'VR1006', true), PHP_URL_QUERY), $q);
        $this->assertSame(['am' => '30000', 'tn' => 'VR1006', 'style' => 'card'], array_diff_key($q, ['s' => 1]));
        $this->assertNull($svc->qrPng(30000, 'VR1006', false, ''), 'unsigned: refused');
        $this->assertNull($svc->qrPng(30001, 'VR1006', false, $q['s']), 'another amount: refused');
        $this->assertNull($svc->qrPng(30000, 'VR1007', false, $q['s']), 'another order: refused');
    }

    public function test_transfer_with_reference_and_enough_money_pays_the_order(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([]);
        $paid = $this->payments([
            ['sepay_id' => 1, 'amount_vnd' => 599000, 'text' => 'VR9999', 'at' => '2026-11-29 20:31:00'],
            ['sepay_id' => 2, 'amount_vnd' => 500000, 'text' => 'VR1001 thieu tien', 'at' => '2026-11-29 20:31:00'],
            ['sepay_id' => 3, 'amount_vnd' => 599000, 'text' => 'MBVCB.123.VR1001 Dima', 'at' => '2026-11-29 20:32:00'],
        ])->reconcile($this->now->modify('+3 minutes'));

        $this->assertCount(1, $paid);
        $this->assertSame($o->id, $paid[0]->id);
        $this->assertSame(3, $this->orders->paidBy[$o->id], 'the short transfer did not count');
        $this->assertSame([], $this->payments([['sepay_id' => 3, 'amount_vnd' => 599000, 'text' => 'VR1001', 'at' => '2026-11-29 20:32:00']])
            ->reconcile($this->now->modify('+4 minutes')), 'never paid twice');
    }

    private function confirmations(array $rows, int &$pulls = 0): \App\Delivery\Services\PaymentConfirmationService
    {
        return new \App\Delivery\Services\PaymentConfirmationService(
            $this->orders, $this->payments($rows), $this->placement(), new StageNotifier($this->orders, $this->bot),
            function () use (&$pulls): void { $pulls++; },
        );
    }

    public function test_staff_hear_once_about_a_paid_order_poster_keeps_refusing(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([]);
        $this->orders->markPaid($o->id, 777, $this->now);
        $this->writer->fail = new \RuntimeException('Poster: product deleted');
        $alerts = [];
        $seen = [];
        $svc = new \App\Delivery\Services\PaymentConfirmationService(
            $this->orders, $this->payments([]), $this->placement(), new StageNotifier($this->orders, $this->bot), null,
            function (string $html) use (&$alerts): void { $alerts[] = $html; },
            function (int $id) use (&$seen): bool { if (isset($seen[$id])) return false; return $seen[$id] = true; },
        );

        $svc->runCron($this->now->modify('+2 minutes'));
        $this->assertSame([], $alerts, 'a short hiccup: the cron just retries');
        $svc->runCron($this->now->modify('+11 minutes'));
        $svc->runCron($this->now->modify('+12 minutes'));
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('№' . $o->id, $alerts[0]);
        $this->assertStringContainsString('599 000', $alerts[0]);
    }

    public function test_cron_pays_and_hands_over_to_poster(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([]);
        $pulls = 0;
        $r = $this->confirmations([['sepay_id' => 3, 'amount_vnd' => 599000, 'text' => 'VR1001', 'at' => '2026-11-29 20:32:00']], $pulls)
            ->runCron($this->now->modify('+3 minutes'));
        $this->assertSame(['paid' => 1, 'submitted' => 1, 'expired' => 0], $r);
        $this->assertSame(1, $pulls, 'SePay pulled once while an order waits');
        $this->assertSame(GuestOrder::STATE_PLACED, $this->orders->find($o->id)->state);
        $this->assertSame(599000, $this->writer->drafts[0]->prepaidVnd);
    }

    public function test_nothing_waiting_means_no_sepay_call(): void
    {
        $pulls = 0;
        $this->confirmations([], $pulls)->runCron($this->now);
        $this->assertSame(0, $pulls);
    }

    public function test_unpaid_order_expires_after_the_window_and_a_late_transfer_revives_it(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([]);
        $c = $this->confirmations([]);
        $this->assertSame(0, $c->runCron($this->now->modify('+29 minutes'))['expired'], 'still inside the window');
        $this->assertSame(1, $c->runCron($this->now->modify('+31 minutes'))['expired']);
        $this->assertSame(GuestOrder::STATE_EXPIRED, $this->orders->find($o->id)->state);
        $this->assertSame([], $this->writer->drafts);
        $this->assertStringContainsString('вышло', end($this->bot->guest)[1]);

        // The guest paid anyway an hour later: money is in, the order goes out.
        $late = $this->confirmations([['sepay_id' => 9, 'amount_vnd' => 599000, 'text' => 'VR1001', 'at' => '2026-11-29 21:30:00']])
            ->runCron($this->now->modify('+70 minutes'));
        $this->assertSame(1, $late['submitted']);
        $this->assertSame(GuestOrder::STATE_PLACED, $this->orders->find($o->id)->state);
    }

    public function test_guest_check_pulls_bank_and_places_the_order(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([]);
        $pulls = 0;
        $after = $this->confirmations([['sepay_id' => 3, 'amount_vnd' => 599000, 'text' => 'VR1001', 'at' => '2026-11-29 20:32:00']], $pulls)
            ->confirm($o, $this->now->modify('+3 minutes'), true);
        $this->assertSame(1, $pulls);
        $this->assertSame(GuestOrder::STATE_PLACED, $after->state);
    }

    public function test_short_transfer_does_not_place_the_order(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([]);
        $after = $this->confirmations([['sepay_id' => 3, 'amount_vnd' => 500000, 'text' => 'VR1001', 'at' => '2026-11-29 20:32:00']])
            ->confirm($o, $this->now->modify('+3 minutes'), true);
        $this->assertSame(GuestOrder::STATE_AWAITING, $after->state);
        $this->assertSame([], $this->writer->drafts);
    }

    public function test_payment_view_has_qr_and_bank_links(): void
    {
        $this->links->link(5, 1043);
        $view = $this->payments([])->view($this->place([]));
        $this->assertSame('VR1001', $view['reference']);
        $this->assertSame('/order/qr.png?am=599000&tn=VR1001', $view['qr_url'], 'our own PNG, food + delivery');
        $this->assertArrayNotHasKey('banks', $view, 'no bank picker: the QR is the payment');
    }

    // ── Tracking + notifications ───────────────────────────────

    public function test_tracking_refreshes_from_poster_and_announces_each_stage_once(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place(['pay' => 'cash']);
        $feed = new FakeFeed(['status' => 1, 'transaction_id' => 33866], ['status' => 1, 'instances' => [
            301 => [['sent' => '2026-11-29 20:31:00', 'ready' => null, 'was_deleted' => false], ['sent' => '2026-11-29 20:31:00', 'ready' => null, 'was_deleted' => false]],
        ]]);
        $notifier = new StageNotifier($this->orders, $this->bot);
        $tracking = new OrderTrackingService($this->orders, $feed, new FakeStats(), $this->payments([]), $notifier);

        $view = $tracking->track($o, $this->now->modify('+2 minutes'));
        $this->assertSame(OrderStage::COOKING, $view['stage']);
        $this->assertSame(33866, $this->orders->find($o->id)->transactionId);
        $guestMsgs = count($this->bot->guest);

        $tracking->track($this->orders->find($o->id), $this->now->modify('+2 minutes +10 seconds'));
        $this->assertSame(1, $feed->calls, 'second poll within 20 s uses the cached snapshot');
        $this->assertCount($guestMsgs, $this->bot->guest, 'cooking is announced once');

        $feed->check = ['status' => 2, 'instances' => []];
        $done = $tracking->track($this->orders->find($o->id), $this->now->modify('+40 minutes'));
        $this->assertSame(OrderStage::DONE, $done['stage']);
        $this->assertStringContainsString('Спасибо', end($this->bot->guest)[1]);
    }

    public function test_unpaid_qr_order_warns_staff_once_and_never_flips_back(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place([]);
        $notifier = new StageNotifier($this->orders, $this->bot);
        $tracking = new OrderTrackingService($this->orders, new FakeFeed(['status' => 0, 'transaction_id' => null]), new FakeStats(), $this->payments([]), $notifier);
        $staffBefore = count($this->bot->staff);

        foreach (['+5 minutes', '+21 minutes', '+22 minutes', '+30 minutes'] as $at) {
            $now = $this->now->modify($at);
            $cur = $this->orders->find($o->id);
            [$stage, $k, $load] = $tracking->evaluate($cur, $now);
            $notifier->stageReached($cur, $stage, $k, $now, $load);
            $notifier->unpaidReminder($this->orders->find($o->id), $stage, $now);
        }

        $this->assertCount($staffBefore + 1, $this->bot->staff, 'exactly one warning');
        $this->assertStringContainsString('не оплачен', end($this->bot->staff));
        $this->assertSame(StageNotifier::UNPAID_ALERTED, $this->orders->stages[$o->id]);
    }

    public function test_guest_name_round_trips_through_poster_client_name(): void
    {
        // Poster splits client_name "Дмитрий Z" into lastname "Дмитрий", firstname "Z".
        $p = \App\Delivery\Domain\GuestProfile::fromPoster(Fakes::posterClient(1, '84901234567', ['lastname' => 'Дмитрий', 'firstname' => 'Z']));
        $this->assertSame('Дмитрий Z', $p->displayName());
    }

    public function test_one_transfer_pays_only_one_order(): void
    {
        $this->links->link(5, 1043);
        $a = $this->place(['mode' => 'pickup', 'address_id' => 0]);
        $b = $this->place(['mode' => 'pickup', 'address_id' => 0]);
        $paid = $this->payments([
            ['sepay_id' => 9, 'amount_vnd' => $a->amountVnd, 'text' => "VR{$a->id} VR{$b->id}", 'at' => '2026-11-29 20:31:00'],
        ])->reconcile($this->now->modify('+2 minutes'));
        $this->assertCount(1, $paid, 'money for one order pays one order');
        $this->assertNull($this->orders->find($b->id)->paidAt);
    }

    public function test_lost_poster_answer_is_recovered_instead_of_duplicating(): void
    {
        $this->links->link(5, 1043);
        $feed = new FakeFeed();
        $feed->foundByMarker = 777;
        $this->writer->fail = new \RuntimeException('Operation timed out');
        $shop = new OnlineOrderConfig();
        $svc = new OrderPlacementService(
            $this->accounts(), $this->menuService(), new CartPricer(),
            new DeliveryQuoteService($shop, new class implements GeocoderInterface {
                public function geocode(string $a): ?GeoPoint { return null; }
                public function reverse(GeoPoint $p): ?string { return null; }
            }, new class implements DeliveryQuoteProviderInterface {
                public function name(): string { return 'x'; }
                public function quote(GeoPoint $f, GeoPoint $t): DeliveryQuote { return DeliveryQuote::ok('x', 1, 1.0, 1); }
            }),
            $this->writer, $this->orders, new StageNotifier($this->orders, $this->bot), new OrderAppConfig($shop), $feed,
        );
        $o = $svc->place($this->user, PlaceOrderRequest::fromInput(['items' => [['product_id' => 301, 'count' => 1]], 'mode' => 'pickup', 'pay' => 'cash']), $this->now);
        $this->assertSame(GuestOrder::STATE_PLACED, $o->state);
        $this->assertSame(777, $o->incomingOrderId);
        $this->assertSame(['TELEGRAM MINI APP · заказ №1001'], $feed->markers);
    }

    public function test_fractional_quantities_are_refused(): void
    {
        $this->expectExceptionMessage('qty_invalid');
        PlaceOrderRequest::fromInput(['items' => [['product_id' => 301, 'count' => 0.01]], 'mode' => 'pickup', 'pay' => 'cash']);
    }

    public function test_bonus_group_is_not_a_discount(): void
    {
        $p = \App\Delivery\Domain\GuestProfile::fromPoster(Fakes::posterClient(1, '84901234567', ['loyalty_type' => '1', 'client_groups_discount' => '7']));
        $this->assertSame(0.0, $p->discountPct());
    }

    public function test_tracking_survives_poster_errors(): void
    {
        $this->links->link(5, 1043);
        $o = $this->place(['pay' => 'cash']);
        $feed = new class implements \App\Delivery\Contracts\PosterOrderFeedInterface {
            public function incomingOrder(int $id): ?array { throw new \RuntimeException('down'); }
            public function check(int $id): ?array { return null; }
            public function findIncomingByMarker(string $marker): ?int { return null; }
        };
        $view = (new OrderTrackingService($this->orders, $feed, new FakeStats(), $this->payments([]), new StageNotifier($this->orders, $this->bot)))
            ->track($o, $this->now);
        $this->assertSame(OrderStage::CONFIRMING, $view['stage']);
    }

    public function test_menu_view_marks_tracked_dishes_and_popular_with_photos(): void
    {
        $view = (new GuestMenuService($this->menu, new FakeStats([301 => 6], 0, [601, 301, 9999]), 15))->view();
        $byId = array_column($view['products'], null, 'id');
        $this->assertTrue($byId[301]['tracked']);
        $this->assertSame(5, $byId[301]['prep_min']);
        $this->assertFalse($byId[101]['tracked'], 'station but no history: default time, not tracked');
        $this->assertSame(15, $byId[101]['prep_min']);
        $this->assertSame(0, $byId[601]['prep_min']);
        $this->assertSame([301], $view['popular'], 'only dishes with a photo that are on the menu');
        $this->assertArrayHasKey(204, $byId, 'variant-only dish with price 0 is still sellable');
    }


    public function test_prep_time_is_one_rule_for_similar_dishes(): void
    {
        // 301 (cat 1, station 2) has history; 999 in the same category has none.
        $menu = new FakeMenu(array_merge(Fakes::menu(), [new \App\Order\Domain\MenuItem(999, 1, 'Комбуча манго', 30000, false, '', [], [], 9, false, 2)]));
        $view = (new GuestMenuService($menu, new FakeStats([301 => 3]), 15))->view();
        $byId = array_column($view['products'], null, 'id');
        $this->assertSame([5, 5], [$byId[301]['prep_min'], $byId[999]['prep_min']], 'no history: the category time, not the 15-min default');
        $this->assertSame([5, 10, 15, 20], array_map([GuestMenuService::class, 'bucket'], [1, 9, 14, 21]));
    }
    public function test_menu_follows_the_site_layout(): void
    {
        $n = static fn(string $ru, string $en) => ['ru' => $ru, 'en' => $en, 'vi' => $ru];
        $site = new class([
            ['section_id' => 1, 'section' => $n('Кухня', 'Kitchen'), 'category_id' => 12, 'category' => $n('Супы', 'Soups'), 'poster_ids' => [301, 9999]],
            ['section_id' => 1, 'section' => $n('Кухня', 'Kitchen'), 'category_id' => 13, 'category' => $n('Пусто', 'Empty'), 'poster_ids' => [9998]],
            ['section_id' => 2, 'section' => $n('Бар', 'Bar'), 'category_id' => 30, 'category' => $n('Пиво', 'Beer'), 'poster_ids' => [601, 301]],
        ]) implements \App\Delivery\Contracts\SiteMenuLayoutInterface {
            public function __construct(private array $l) {}
            public function layout(): array { return $this->l; }
        };
        $view = (new GuestMenuService($this->menu, new FakeStats([], 0, [301]), 15, null, $site))->view();

        $this->assertSame([12, 30], array_column($view['categories'], 'id'), 'site order; empty categories dropped');
        $this->assertSame('Soups', $view['categories'][0]['names']['en']);
        $this->assertSame('Bar', $view['categories'][1]['section']['en']);
        $this->assertSame([[301, 12], [601, 30]], array_map(fn($p) => [$p['id'], $p['category_id']], $view['products']),
            'only dishes published on the site, each once, unknown ids skipped (hookah is not on the site)');
        $this->assertSame([], $view['popular']);

        $broken = new class implements \App\Delivery\Contracts\SiteMenuLayoutInterface {
            public function layout(): array { throw new \RuntimeException('db down'); }
        };
        $fallback = (new GuestMenuService($this->menu, new FakeStats(), 15, null, $broken))->view();
        $this->assertContains(700, array_column($fallback['products'], 'id'), 'no layout: the Poster menu as before');
    }
}
