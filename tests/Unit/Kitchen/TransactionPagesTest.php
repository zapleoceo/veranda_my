<?php

declare(strict_types=1);

namespace Tests\Unit\Kitchen;

use App\Classes\KitchenAnalytics;
use App\Classes\PosterAPI;
use App\Infrastructure\Database;
use App\Infrastructure\PosterApiClient;
use App\Kitchen\TransactionPages;
use App\Repositories\MetaRepository;
use App\Services\KitchenSyncService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A day with exactly 100 checks used to hang the kitchen sync until memory ran out. */
final class TransactionPagesTest extends TestCase
{
    private int $calls = 0;

    /** Poster as seen in production: limit/offset change nothing. */
    #[DataProvider('daySizes')]
    public function test_full_list_every_time_is_read_once(int $checks, int $calls): void
    {
        $got = TransactionPages::all($this->ignoringPages(self::checks($checks)), []);

        $this->assertSame(self::checks($checks), $got);
        $this->assertSame($calls, $this->calls);
    }

    public static function daySizes(): array
    {
        return ['none' => [0, 1], '99' => [99, 1], 'exactly 100' => [100, 2], '101' => [101, 1]];
    }

    /** If Poster does page, every page is still read. */
    public function test_real_pages_are_all_read(): void
    {
        foreach ([[250, 3], [200, 3]] as [$checks, $calls]) {
            $this->calls = 0;
            $all = self::checks($checks);
            $got = TransactionPages::all(function (array $p) use ($all): array {
                $this->calls++;
                return array_slice($all, $p['offset'], $p['limit']);
            }, ['status' => 0]);

            $this->assertSame($all, $got);
            $this->assertSame($calls, $this->calls);
        }
    }

    public function test_kitchen_stats_finish_on_a_day_with_100_checks(): void
    {
        $fetch = $this->ignoringPages(self::checks(100));
        $api = $this->createStub(PosterAPI::class);
        $api->method('request')->willReturnCallback(
            static fn(string $method, array $params = []) => $method === 'dash.getTransactions' ? $fetch($params) : []
        );

        $rows = (new KitchenAnalytics($api))->getStatsForPeriod('2026-12-25', '2026-12-25');

        $this->assertCount(100, $rows);
        $this->assertSame(2, $this->calls);
    }

    public function test_open_checks_reconcile_on_a_day_with_100_checks(): void
    {
        $closed = array_map(static fn(array $t) => ['status' => 2, 'date_close' => 1798196400000] + $t, self::checks(100));
        $fetch = $this->ignoringPages($closed);
        $poster = $this->createStub(PosterApiClient::class);
        $poster->method('request')->willReturnCallback(static fn(string $method, array $params = []) => $fetch($params));
        $stmt = $this->createStub(\PDOStatement::class);
        $stmt->method('fetchAll')->willReturn([['transaction_id' => 1], ['transaction_id' => 100]]);
        $stmt->method('rowCount')->willReturn(1);
        $db = $this->createStub(Database::class);
        $db->method('query')->willReturn($stmt);

        $sync = new KitchenSyncService($db, $poster, $this->createStub(MetaRepository::class), new \DateTimeZone('Asia/Ho_Chi_Minh'));
        $closedCount = (new \ReflectionMethod($sync, '_reconcileOpenStatus'))->invoke($sync, '2026-12-25');

        $this->assertSame(2, $closedCount);
        $this->assertSame(2, $this->calls);
    }

    private function ignoringPages(array $checks): \Closure
    {
        return function (array $params) use ($checks): array {
            // Without the fix this would never end; fail instead of hanging CI.
            if (++$this->calls > 5) throw new \LogicException('Endless paging');
            return $checks;
        };
    }

    /** @return list<array> */
    private static function checks(int $n): array
    {
        $out = [];
        for ($id = 1; $id <= $n; $id++) {
            $out[] = [
                'transaction_id' => (string) $id,
                'status'         => '1',
                'name'           => 'Waiter',
                'date_start'     => 1798196400000,
                'products'       => [['product_id' => 5, 'count' => 1]],
                'history'        => [['type_history' => 'sendtokitchen', 'time' => '1798196400000', 'value_text' => [['product_id' => 5, 'count' => 1]]]],
            ];
        }
        return $out;
    }
}
