<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Domain\BankLinks;
use App\Delivery\Domain\GuestAddress;
use App\Delivery\Domain\GuestProfile;
use App\Delivery\Domain\PaymentReference;
use App\Delivery\Domain\PlaceOrderRequest;
use App\Delivery\Domain\TelegramUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Delivery\Support\Fakes;

require_once __DIR__ . '/Support/Fakes.php';

final class DomainTest extends TestCase
{
    // ── PaymentReference ─────────────────────────────────────────

    #[DataProvider('referenceProvider')]
    public function test_reference_is_found_in_bank_descriptions(string $text, array $ids): void
    {
        $this->assertSame($ids, PaymentReference::find($text));
    }

    public static function referenceProvider(): array
    {
        return [
            'plain'           => ['VR1001', [1001]],
            'bank prefix'     => ['MBVCB.17281258076.318473.VR1001 thanh toan', [1001]],
            'lower + space'   => ['chuyen tien vr 1002', [1002]],
            'dash'            => ['VR-1003 IVANOV', [1003]],
            'glued letters'   => ['CVR1001 transfer', []],
            'longer number'   => ['VR10011', [10011]],
            'two refs'        => ['VR1001 VR1002 VR1001', [1001, 1002]],
            'nothing'         => ['ZAPOROZHETS DMYTRO Transfer', []],
        ];
    }

    public function test_reference_for_rejects_bad_ids(): void
    {
        $this->assertSame('VR1001', PaymentReference::for(1001));
        $this->expectException(\InvalidArgumentException::class);
        PaymentReference::for(0);
    }

    // ── GuestProfile ─────────────────────────────────────────────

    public function test_profile_takes_the_larger_discount_and_cleans_poster_fields(): void
    {
        $p = GuestProfile::fromPoster(Fakes::posterClient(1043, '84901234567', [
            'discount_per' => '5', 'birthday' => '1990-03-14', 'addresses' => [
                ['id' => '3', 'address1' => 'Old street', 'lat' => '0', 'lng' => '0'],
                ['id' => '9', 'address1' => 'New street', 'lat' => '12.2', 'lng' => '109.1'],
                ['id' => '0', 'address1' => 'broken'],
                ['id' => '4', 'address1' => ''],
            ],
        ]));
        $this->assertSame(10.0, $p->discountPct(), 'group 10% beats personal 5%');
        $this->assertSame('1990-03-14', $p->birthday);
        $this->assertSame('+84901234567', $p->phone);
        $this->assertSame(4860000, $p->spentVnd, 'total_payed_sum is minor units');
        $this->assertSame([9, 3], array_map(fn(GuestAddress $a) => $a->id, $p->addresses), 'newest first, broken rows dropped');
        $this->assertNull($p->addresses[1]->lat, '0,0 pin means unknown');
        $this->assertNull(GuestProfile::fromPoster(Fakes::posterClient(1))->birthday, '0000-00-00 is no birthday');
    }

    public function test_saved_address_is_not_doubled_when_reused(): void
    {
        $a = GuestAddress::fromPoster(['id' => 5, 'address1' => 'кв. 1204, Tran Phu 86 (башня B)', 'address2' => 'кв. 1204', 'comment' => 'башня B', 'lat' => '12.2', 'lng' => '109.1']);
        $this->assertSame('кв. 1204, Tran Phu 86 (башня B)', $a->toDeliveryAddress()->fullText());
        $this->assertNotNull($a->toDeliveryAddress()->point);
    }

    public function test_long_poster_name_keeps_the_patronymic_part(): void
    {
        $p = \App\Delivery\Domain\GuestProfile::fromPoster([
            'client_id' => 469, 'lastname' => 'Українці', 'firstname' => 'на', 'patronymic' => 'Шрі-Ланці admin', 'phone_number' => '94766056242',
        ]);
        $this->assertSame('Українці на Шрі-Ланці admin', $p->displayName());
        $this->assertSame('+94766056242', $p->phone);
    }

    // ── TelegramUser ─────────────────────────────────────────────

    public function test_telegram_user_needs_an_id(): void
    {
        $this->assertSame('Гость', (new TelegramUser(5, ''))->displayName());
        $this->expectException(\InvalidArgumentException::class);
        TelegramUser::fromArray(['first_name' => 'x']);
    }

    // ── PlaceOrderRequest ────────────────────────────────────────

    private function req(array $over = []): array
    {
        return $over + ['items' => [['product_id' => 301, 'count' => 1]], 'mode' => 'delivery', 'pay' => 'qr', 'address_id' => 7];
    }

    #[DataProvider('badRequestProvider')]
    public function test_request_validation_codes(array $body, string $code): void
    {
        $this->expectExceptionMessage($code);
        PlaceOrderRequest::fromInput($body);
    }

    public static function badRequestProvider(): array
    {
        $ok = ['items' => [['product_id' => 301, 'count' => 1]], 'mode' => 'pickup', 'pay' => 'cash'];
        return [
            'empty cart'      => [['items' => [['product_id' => 0, 'count' => 1]]] + $ok, 'cart_empty'],
            'too many'        => [['items' => [['product_id' => 1, 'count' => 51]]] + $ok, 'qty_too_large'],
            'mode'            => [['mode' => 'drone'] + $ok, 'mode_invalid'],
            'pay'             => [['pay' => 'card'] + $ok, 'pay_invalid'],
            'no address'      => [['mode' => 'delivery'] + $ok, 'address_required'],
            'empty address'   => [['mode' => 'delivery', 'address' => ['address' => '']] + $ok, 'address_invalid'],
            'bad time'        => [['time' => '25:00'] + $ok, 'time_invalid'],
        ];
    }

    public function test_request_parses_new_address_and_trims_comment(): void
    {
        $r = PlaceOrderRequest::fromInput($this->req(['address_id' => 0, 'address' => ['address' => 'Le Thanh Ton 9', 'apartment' => '512'], 'comment' => str_repeat('я', 500)]));
        $this->assertNull($r->addressId);
        $this->assertSame('512, Le Thanh Ton 9', $r->newAddress->fullText());
        $this->assertSame(400, mb_strlen($r->comment));
    }

    public function test_scheduled_time_rolls_to_tomorrow_and_needs_lead_time(): void
    {
        $now = new \DateTimeImmutable('2026-11-29 21:00:00');
        $this->assertSame('2026-11-30 10:00', PlaceOrderRequest::fromInput($this->req(['time' => '10:00']))->scheduledAt($now, 40)->format('Y-m-d H:i'));
        $this->assertSame('2026-11-29 22:00', PlaceOrderRequest::fromInput($this->req(['time' => '22:00']))->scheduledAt($now, 40)->format('Y-m-d H:i'));
        $this->assertNull(PlaceOrderRequest::fromInput($this->req(['time' => 'asap']))->scheduledAt($now, 40));
        $this->expectExceptionMessage('time_too_soon');
        PlaceOrderRequest::fromInput($this->req(['time' => '21:30']))->scheduledAt($now, 40);
    }

    // ── BankLinks ────────────────────────────────────────────────

    public function test_bank_links_carry_amount_and_reference(): void
    {
        $links = BankLinks::for('96247VQ9UU', 'BIDV', 361000, 'VR1001');
        $this->assertCount(count(BankLinks::APPS), $links);
        $this->assertSame('https://dl.vietqr.io/pay?app=mb&ba=96247VQ9UU%40bidv&am=361000&tn=VR1001', $links[0]['url']);
        $this->assertSame(['mb', 'icb', 'bidv', 'acb', 'ocb'], array_column(array_filter($links, fn($l) => $l['autofill']), 'app'), 'apps that fill amount and reference come first');
        $this->assertSame([], BankLinks::for('', 'bidv', 1, 'VR1'));
        $this->assertSame([], BankLinks::for('x', 'bidv', 0, 'VR1'));
    }

    public function test_android_intent_gives_the_transfer_to_the_bank_package(): void
    {
        $https = BankLinks::https('bidv', '96247VQ9UU', 'bidv', 30000, 'VR1006');
        $this->assertSame(
            'intent://dl.vietqr.io/pay?app=bidv&ba=96247VQ9UU%40bidv&am=30000&tn=VR1006#Intent;scheme=https;package=com.vnpay.bidv;S.browser_fallback_url=https%3A%2F%2Fx%2Fopen;end',
            BankLinks::androidIntent('bidv', $https, 'https://x/open'),
            'autofill app gets the dl.vietqr.io link itself, by package');
        $this->assertSame(
            'intent://#Intent;scheme=vietcombankmobile;package=com.VCB;S.browser_fallback_url=https%3A%2F%2Fx%2Fopen;end',
            BankLinks::androidIntent('vcb', (string)BankLinks::https('vcb', 'a', 'bidv', 1, 'VR1'), 'https://x/open'),
            'an app that ignores the link is just opened');
        $this->assertNull(BankLinks::androidIntent('evil', 'https://x', 'https://x'));
        $this->assertSame('https://play.google.com/store/apps/details?id=com.mbmobile', BankLinks::storeUrl('mb'));
    }
}
