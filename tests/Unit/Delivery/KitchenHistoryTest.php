<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Kitchen\KitchenHistory;
use PHPUnit\Framework\TestCase;

final class KitchenHistoryTest extends TestCase
{
    /** 2026-11-29 20:00:00 +07:00 in Poster milliseconds */
    private const T0 = 1_795_957_200_000;

    private static function at(int $min): int { return self::T0 + $min * 60_000; }

    public function test_send_and_finish_pair_up_per_portion_in_both_value_text_shapes(): void
    {
        $history = [
            ['type_history' => 'sendtokitchen', 'time' => self::at(0), 'value_text' => ['products' => [['product_id' => 301, 'count' => 2]], 'deviceId' => 'x']],
            ['type_history' => 'sendtokitchen', 'time' => self::at(1), 'value_text' => json_encode([['product_id' => 101, 'count' => 1]])],
            ['type_history' => 'finishedcooking', 'time' => self::at(6), 'value' => 301],
        ];
        $i = KitchenHistory::instances($history, [301 => 2, 101 => 1]);

        $this->assertCount(2, $i[301]);
        $this->assertSame(KitchenHistory::formatTimestamp(self::at(0)), $i[301][0]['sent']);
        $this->assertSame(KitchenHistory::formatTimestamp(self::at(6)), $i[301][0]['ready']);
        // The second portion has no own finish event: it falls back to the last one (Poster's single «Готово» for the line).
        $this->assertSame(KitchenHistory::formatTimestamp(self::at(6)), $i[301][1]['ready']);
        $this->assertNull($i[101][0]['ready']);
        $this->assertSame(KitchenHistory::formatTimestamp(self::at(1)), $i[101][0]['sent']);
    }

    public function test_deleted_portion_is_flagged(): void
    {
        $history = [
            ['type_history' => 'sendtokitchen', 'time' => self::at(0), 'value_text' => [['product_id' => 301, 'count' => 2]]],
            ['type_history' => 'deleteitem', 'time' => self::at(2), 'value' => 301],
        ];
        $i = KitchenHistory::instances($history, [301 => 2]);
        $this->assertFalse($i[301][0]['was_deleted']);
        $this->assertTrue($i[301][1]['was_deleted']);
    }

    public function test_live_mode_closes_send_batches_not_single_portions(): void
    {
        // Verified on real checks: one «Готово» per sendtokitchen, however many portions it carried.
        $history = [
            ['type_history' => 'sendtokitchen', 'time' => self::at(0), 'value_text' => ['products' => [['product_id' => 204, 'count' => 2]]]],
            ['type_history' => 'sendtokitchen', 'time' => self::at(3), 'value_text' => ['products' => [['product_id' => 204, 'count' => 1]]]],
            ['type_history' => 'finishedcooking', 'time' => self::at(9), 'value' => 204],
        ];
        $i = KitchenHistory::liveInstances($history, [204 => 4]);
        $this->assertCount(4, $i[204]);
        $this->assertNotNull($i[204][0]['ready']);
        $this->assertNotNull($i[204][1]['ready'], 'second portion of the first batch is ready too');
        $this->assertNull($i[204][2]['ready'], 'the second batch is still cooking');
        $this->assertNotNull($i[204][2]['sent']);
        $this->assertNull($i[204][3]['sent'], 'fourth portion not sent yet');
    }

    public function test_times_are_nha_trang_local(): void
    {
        $this->assertSame('2026-11-29 20:00:00', KitchenHistory::formatTimestamp(self::T0));
    }
}
