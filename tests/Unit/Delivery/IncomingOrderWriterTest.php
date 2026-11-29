<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Classes\PosterAPI;
use App\OnlineOrder\Contracts\IncomingOrderWriterInterface;
use App\OnlineOrder\Domain\CustomerInfo;
use App\OnlineOrder\Domain\DeliveryAddress;
use App\OnlineOrder\Domain\DeliveryQuote;
use App\OnlineOrder\Domain\GeoPoint;
use App\OnlineOrder\Domain\IncomingOrderDraft;
use App\OnlineOrder\Services\IncomingOrderService;
use App\OnlineOrder\Services\PosterIncomingOrderWriter;
use App\Order\Domain\CartLine;
use App\Payday3\Contracts\PosterApiProviderInterface;
use PHPUnit\Framework\TestCase;

final class IncomingOrderWriterTest extends TestCase
{
    private function lines(): array
    {
        return [CartLine::fromInput(['product_id' => 301, 'count' => 2]),
                CartLine::fromInput(['product_id' => 101, 'count' => 1, 'modificator_id' => 5, 'modifications' => [['id' => 55, 'count' => 1]]])];
    }

    public function test_delivery_params_follow_poster_quirks(): void
    {
        $p = PosterIncomingOrderWriter::params(new IncomingOrderDraft(
            phone: '+84 90 123',
            firstName: 'Дима 🛵',
            lastName: 'Z',
            serviceMode: IncomingOrderDraft::MODE_DELIVERY,
            lines: $this->lines(),
            comment: "🌶️ поострее\nвторая строка",
            address: new DeliveryAddress('Tran Phu 86', new GeoPoint(12.24, 109.19), 'кв. 1204', 'башня B'),
            deliveryPriceVnd: 28000,
            clientId: 1043,
            email: 'a@b.c',
            deliveryTime: new \DateTimeImmutable('2026-11-29 20:30:00'),
        ), 1);

        $this->assertSame('84 90 123', $p['phone'], 'Poster rejects the leading +');
        $this->assertSame('Дима', $p['first_name'], 'emoji would NULL the whole field');
        $this->assertSame("поострее\nвторая строка", $p['comment']);
        $this->assertSame(3, $p['service_mode']);
        $this->assertSame(1043, $p['client_id']);
        $this->assertSame('2026-11-29 20:30:00', $p['delivery_time']);
        $this->assertSame(2800000, $p['delivery_price'], 'delivery_price is VND × 100');
        $this->assertSame('кв. 1204, Tran Phu 86 (башня B)', $p['client_address']['address1'], 'address1 carries the full line');
        $this->assertSame('12.24', $p['client_address']['lat']);
        $this->assertSame(['product_id' => 101, 'count' => 1.0, 'modificator_id' => 5, 'modification' => '[{"m":55,"a":1}]'], $p['products'][1]);
    }

    public function test_pickup_has_no_address_and_mode_2(): void
    {
        $p = PosterIncomingOrderWriter::params(new IncomingOrderDraft(
            phone: '84901234567', firstName: 'A', lastName: '', serviceMode: IncomingOrderDraft::MODE_PICKUP,
            lines: $this->lines(), comment: 'x',
        ), 1);
        $this->assertSame(2, $p['service_mode']);
        $this->assertArrayNotHasKey('address', $p);
        $this->assertArrayNotHasKey('client_address', $p);
        $this->assertArrayNotHasKey('delivery_price', $p);
        $this->assertArrayNotHasKey('client_id', $p);
    }

    public function test_prepaid_order_carries_poster_payment_block(): void
    {
        $p = PosterIncomingOrderWriter::params(new IncomingOrderDraft(
            phone: '', firstName: 'GZ Dima', lastName: '', serviceMode: 2, lines: $this->lines(), comment: 'x',
            clientId: 6, prepaidVnd: 85500,
        ), 1);
        $this->assertSame(['type' => 1, 'sum' => 8550000, 'currency' => 'VND'], $p['payment']);
        $this->assertArrayNotHasKey('phone', $p, 'card attached by client_id; foreign phones never sent');
        $this->assertSame(6, $p['client_id']);

        $cash = PosterIncomingOrderWriter::params(new IncomingOrderDraft('', 'A', '', 2, $this->lines(), 'x', clientId: 6), 1);
        $this->assertArrayNotHasKey('payment', $cash, 'Poster: no prepayment → no payment block');
    }

    public function test_draft_refuses_inconsistent_orders(): void
    {
        foreach ([
            'address_required' => fn() => new IncomingOrderDraft('84901234567', 'A', '', 3, $this->lines(), ''),
            'cart_empty'       => fn() => new IncomingOrderDraft('84901234567', 'A', '', 2, [], ''),
            'phone_invalid'    => fn() => new IncomingOrderDraft('12', 'A', '', 2, $this->lines(), ''),
            'unsupported_service_mode' => fn() => new IncomingOrderDraft('84901234567', 'A', '', 1, $this->lines(), ''),
        ] as $code => $make) {
            try { $make(); $this->fail("expected $code"); }
            catch (\InvalidArgumentException $e) { $this->assertSame($code, $e->getMessage()); }
        }
    }

    public function test_writer_returns_the_poster_id_and_fails_loudly_without_one(): void
    {
        $api = $this->createMock(PosterAPI::class);
        $provider = $this->createMock(PosterApiProviderInterface::class);
        $provider->method('client')->willReturn($api);
        $api->method('request')->willReturnOnConsecutiveCalls(['incoming_order_id' => 777], []);
        $w = new PosterIncomingOrderWriter($provider, 1);
        $draft = new IncomingOrderDraft('84901234567', 'A', '', 2, $this->lines(), '');

        $this->assertSame(777, $w->write($draft));
        $this->expectException(\RuntimeException::class);
        $w->write($draft);
    }

    public function test_onlineorder_service_still_sends_its_delivery_order_through_the_writer(): void
    {
        $writer = new class implements IncomingOrderWriterInterface {
            public ?IncomingOrderDraft $d = null;
            public function write(IncomingOrderDraft $draft): int { $this->d = $draft; return 352; }
        };
        $res = (new IncomingOrderService($writer))->create(
            new CustomerInfo('Иван Петров', '+84901234567'),
            new DeliveryAddress('Hung Vuong 48'),
            $this->lines(),
            ['Борщ', 'Шашлык'],
            'позвонить',
            DeliveryQuote::ok('grab', 25000, 2.1, 15),
        );

        $this->assertSame(['incoming_order_id' => 352], $res);
        $this->assertSame(3, $writer->d->serviceMode);
        $this->assertSame('Иван', $writer->d->firstName);
        $this->assertSame('Петров', $writer->d->lastName);
        $this->assertSame(25000, $writer->d->deliveryPriceVnd);
        $this->assertStringContainsString('ОНЛАЙН-ДОСТАВКА (veranda.my/onlineorder)', $writer->d->comment);
        $this->assertStringContainsString('Клиент: позвонить', $writer->d->comment);
    }
}
