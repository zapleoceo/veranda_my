<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Domain\DishProgress;
use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\KitchenProgress;
use App\Delivery\Domain\OrderLine;
use App\Delivery\Domain\OrderStage;
use PHPUnit\Framework\TestCase;

final class OrderStageTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-11-29 20:30:00', new \DateTimeZone('Asia/Ho_Chi_Minh'));
    }

    private function lines(): array
    {
        return [
            new OrderLine(301, 'Борщ', 2, 190000, 6, true),
            new OrderLine(101, 'Шашлык', 1, 120000, 18, true),
            new OrderLine(601, 'Пиво', 1, 35000, 0, false),
        ];
    }

    private function order(array $o = []): GuestOrder
    {
        return new GuestOrder(
            id: 1001, tgUserId: 5, clientId: 1043, state: $o['state'] ?? GuestOrder::STATE_PLACED,
            mode: $o['mode'] ?? GuestOrder::MODE_DELIVERY, payMethod: $o['pay'] ?? GuestOrder::PAY_QR,
            amountVnd: 345000, discountPct: 10, deliveryFeeVnd: 28000, addressText: 'Tran Phu 86', travelMin: 12,
            lines: $this->lines(), createdAt: $this->now->modify('-20 minutes'),
            scheduledAt: $o['scheduled'] ?? null, incomingOrderId: 531,
            paidAt: array_key_exists('paid', $o) ? $o['paid'] : $this->now->modify('-15 minutes'),
            incomingStatus: $o['incoming'] ?? 1, transactionId: array_key_exists('tx', $o) ? $o['tx'] : 33866,
            transactionStatus: $o['txStatus'] ?? 1, kitchen: $o['kitchen'] ?? [],
        );
    }

    private function kitchen(): array
    {
        return [
            301 => [['sent' => '2026-11-29 20:20:00', 'ready' => '2026-11-29 20:26:00', 'was_deleted' => false],
                    ['sent' => '2026-11-29 20:20:00', 'ready' => null, 'was_deleted' => false]],
            101 => [['sent' => '2026-11-29 20:22:00', 'ready' => null, 'was_deleted' => false]],
        ];
    }

    public function test_check_opened_by_poster_on_arrival_is_not_acceptance(): void
    {
        // Prod, shift closed: incoming status 0 «new», yet Poster already opened check 34001.
        $o = $this->order(['incoming' => 0, 'tx' => 34001, 'txStatus' => 0, 'pay' => GuestOrder::PAY_CASH]);
        $this->assertFalse($o->isAccepted());
        $k = KitchenProgress::compute($this->lines(), [], $o->isAccepted(), $this->now);
        $this->assertSame(OrderStage::CONFIRMING, OrderStage::resolve($o, $k));
    }

    public function test_kitchen_activity_counts_as_accepted_even_if_status_lags(): void
    {
        $o = $this->order(['incoming' => 0, 'kitchen' => $this->kitchen()]);
        $this->assertTrue($o->isAccepted());
        $this->assertTrue($this->order(['incoming' => 1, 'kitchen' => []])->isAccepted());
    }

    public function test_dish_progress_from_kitchen_events(): void
    {
        $k = KitchenProgress::compute($this->lines(), $this->kitchen(), true, $this->now);
        [$borscht, $shashlik, $beer] = $k->dishes;

        $this->assertSame(DishProgress::COOKING, $borscht->state, 'one of two portions is ready');
        $this->assertSame(1, $borscht->readyPortions);
        $this->assertSame(1, $borscht->remainingMin, 'overdue dishes still show at least a minute');
        $this->assertSame(DishProgress::COOKING, $shashlik->state);
        $this->assertSame(10, $shashlik->remainingMin, '18 min prep, sent 8 min ago');
        $this->assertSame(DishProgress::READY, $beer->state, 'nothing to cook: ready once accepted');
        $this->assertSame(10, $k->remainingMin());
        $this->assertFalse($k->allReady());
    }

    public function test_busy_kitchen_stretches_prep_time(): void
    {
        $k = KitchenProgress::compute($this->lines(), $this->kitchen(), true, $this->now, OrderStage::loadFactor(18));
        $this->assertSame(1.5, OrderStage::loadFactor(18));
        $this->assertSame(1.0, OrderStage::loadFactor(3));
        $this->assertSame(19, $k->dishes[1]->remainingMin, '18 × 1.5 = 27 − 8');
    }

    public function test_deleted_portions_are_ignored_and_missing_kitchen_data_is_queued(): void
    {
        $kitchen = [301 => [['sent' => null, 'ready' => null, 'was_deleted' => true]]];
        $k = KitchenProgress::compute($this->lines(), $kitchen, true, $this->now);
        $this->assertSame(DishProgress::QUEUED, $k->dishes[0]->state);
        $this->assertSame(6, $k->dishes[0]->remainingMin);
    }

    public function test_product_swapped_out_of_the_check_does_not_block_ready(): void
    {
        // The check has borscht (ready) but the shashlik was replaced in Poster.
        $kitchen = [301 => [['sent' => '2026-11-29 20:20:00', 'ready' => '2026-11-29 20:26:00'], ['sent' => '2026-11-29 20:20:00', 'ready' => '2026-11-29 20:26:00']]];
        $k = KitchenProgress::compute($this->lines(), $kitchen, true, $this->now);
        $this->assertTrue($k->allReady());
    }

    public function test_stage_resolution(): void
    {
        $empty = KitchenProgress::compute($this->lines(), [], false, $this->now);
        $cooking = KitchenProgress::compute($this->lines(), $this->kitchen(), true, $this->now);
        $allReady = KitchenProgress::compute($this->lines(), [
            301 => [['sent' => '2026-11-29 20:20:00', 'ready' => '2026-11-29 20:26:00'], ['sent' => '2026-11-29 20:20:00', 'ready' => '2026-11-29 20:27:00']],
            101 => [['sent' => '2026-11-29 20:10:00', 'ready' => '2026-11-29 20:28:00']],
        ], true, $this->now);

        $this->assertSame(OrderStage::AWAIT_PAYMENT, OrderStage::resolve($this->order(['paid' => null, 'tx' => null, 'incoming' => 0]), $empty));
        $this->assertSame(OrderStage::AWAIT_PAYMENT, OrderStage::resolve($this->order(['paid' => null]), $cooking), 'accepted but unpaid still waits for money');
        $this->assertSame(OrderStage::CONFIRMING, OrderStage::resolve($this->order(['pay' => 'cash', 'paid' => null, 'tx' => null, 'incoming' => 0]), $empty));
        $this->assertSame(OrderStage::COOKING, OrderStage::resolve($this->order(), $cooking));
        $this->assertSame(OrderStage::READY, OrderStage::resolve($this->order(), $allReady));
        $this->assertSame(OrderStage::DONE, OrderStage::resolve($this->order(['txStatus' => 2]), $cooking));
        $this->assertSame(OrderStage::CANCELED, OrderStage::resolve($this->order(['incoming' => 7]), $cooking));
        $this->assertSame(OrderStage::CANCELED, OrderStage::resolve($this->order(['txStatus' => 3]), $cooking));
        $this->assertSame(OrderStage::FAILED, OrderStage::resolve($this->order(['state' => 'failed']), $cooking));
    }

    public function test_eta_by_stage(): void
    {
        $cooking = KitchenProgress::compute($this->lines(), $this->kitchen(), true, $this->now);
        // cooking: 10 min kitchen + 5 handover + 12 drive
        $this->assertSame('20:57', OrderStage::eta($this->order(), OrderStage::COOKING, $cooking, $this->now)->format('H:i'));
        // not accepted yet: 3 min to accept + slowest dish 18 min + 5 + 12
        $empty = KitchenProgress::compute($this->lines(), [], false, $this->now);
        $this->assertSame('21:08', OrderStage::eta($this->order(['tx' => null]), OrderStage::CONFIRMING, $empty, $this->now)->format('H:i'));
        // pickup ready: now
        $this->assertSame('20:30', OrderStage::eta($this->order(['mode' => 'pickup']), OrderStage::READY, $cooking, $this->now)->format('H:i'));
        // scheduled later than the estimate wins
        $late = $this->order(['scheduled' => $this->now->setTime(22, 0)]);
        $this->assertSame('22:00', OrderStage::eta($late, OrderStage::COOKING, $cooking, $this->now)->format('H:i'));
        $this->assertNull(OrderStage::eta($this->order(), OrderStage::DONE, $cooking, $this->now));
    }
}
