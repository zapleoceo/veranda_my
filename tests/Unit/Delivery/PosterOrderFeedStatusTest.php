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
}
