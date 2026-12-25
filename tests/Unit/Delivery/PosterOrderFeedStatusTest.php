<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Services\PosterOrderFeed;
use PHPUnit\Framework\TestCase;

final class PosterOrderFeedStatusTest extends TestCase
{
    public function test_emptied_and_closed_check_is_a_cancellation(): void
    {
        // Live case (check 34038): items removed, closed «без оплаты».
        $this->assertSame(3, PosterOrderFeed::status(['status' => '2', 'sum' => '0', 'payed_sum' => '0', 'pay_type' => '0']));
    }

    public function test_paid_checks_stay_closed(): void
    {
        $this->assertSame(2, PosterOrderFeed::status(['status' => '2', 'sum' => '6000000', 'payed_sum' => '3000000']), 'paid from deposit');
        $this->assertSame(2, PosterOrderFeed::status(['status' => '2', 'sum' => '6000000', 'payed_sum' => '0']), '100% discount still has a sum');
        $this->assertSame(1, PosterOrderFeed::status(['status' => '1', 'sum' => '0']), 'open empty check is just open');
        $this->assertSame(3, PosterOrderFeed::status(['status' => '3', 'sum' => '6000000']));
    }
    public function test_order_recovery_needs_exact_first_line_and_unique_id(): void
    {
        $m = 'TELEGRAM MINI APP · заказ №12';
        $rows = [
            ['incoming_order_id' => 8, 'comment' => $m . "3\ntext"],
            ['incoming_order_id' => 9, 'comment' => "other\n" . $m],
            ['incoming_order_id' => 10, 'comment' => $m . "\r\ntext"],
        ];
        self::assertSame(10, \App\Delivery\Services\PosterOrderFeed::matchingIncomingId($rows, $m));
        $rows[] = ['incoming_order_id' => 11, 'comment' => $m . "\ntext"];
        self::assertNull(\App\Delivery\Services\PosterOrderFeed::matchingIncomingId($rows, $m));
        self::assertNull(\App\Delivery\Services\PosterOrderFeed::matchingIncomingId(array_slice($rows, 0, 2), $m));
    }
    public function test_client_id_zero_and_unknown_are_not_the_same(): void
    {
        self::assertNull(PosterOrderFeed::clientId([]));
        self::assertNull(PosterOrderFeed::clientId(['client_id' => null]));
        self::assertNull(PosterOrderFeed::clientId(['client_id' => '']));
        self::assertSame(0, PosterOrderFeed::clientId(['client_id' => '0']));
        self::assertSame(42, PosterOrderFeed::clientId(['client_id' => '42']));
        self::assertNull(PosterOrderFeed::clientId(['client_id' => -1]));
    }
}
