<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Domain\Caller;
use App\Mcp\Services\McpServer;
use App\Mcp\Services\ToolRegistry;
use App\Payday3\Contracts\PosterApiProviderInterface;
use Banya\Model;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;

require_once __DIR__ . '/Fakes.php';

final class BanyaToolsTest extends TestCase
{
    public function testDayAndLeapMonthProjectOnlyTotalsAcrossAllPages(): void
    {
        $first = [
            'transaction_id' => '701', 'table_id' => '13', 'payed_sum' => '25000', 'client_phone' => 'private',
            'products' => [
                ['product_id' => '7', 'payed_sum' => 0, 'product_price' => 1000, 'num' => '1.5'],
                ['product_id' => '8', 'payed_sum' => 9000],
            ],
        ];
        $poster = self::poster(static fn (array $params): array => match ($params['next_tr'] ?? null) {
            null => [$first, ['transaction_id' => 702, 'table_id' => 19, 'payed_sum' => 50000],
                ['transaction_id' => 703, 'table_id' => 13, 'payed_sum' => 0]],
            703 => [$first, [
                'transaction_id' => 704, 'table_id' => 141, 'sum' => 12000, 'spot_id' => 2,
                'products' => [['product_id' => 7, 'product_sum' => 2000]],
            ]],
            704 => [],
        });
        $server = self::server($poster);
        $totals = ['checks' => 2, 'sum_minor' => 37000, 'hookah_sum_minor' => 3500, 'without_hookah_sum_minor' => 33500];

        self::assertSame(['date' => '2028-02-29', 'totals' => $totals],
            self::report($server, 'banya_day_report', ['date' => '2028-02-29']));
        self::assertSame(['date_from' => '2028-02-01', 'date_to' => '2028-02-29', 'totals' => $totals],
            self::report($server, 'banya_month_report', ['month' => '2028-02']));

        $expectedCalls = [];
        foreach (['20280229', '20280201'] as $from) {
            $expectedCalls[] = ['method' => 'menu.getProducts', 'params' => [], 'http' => 'GET'];
            $expectedCalls[] = ['method' => 'access.getSpots', 'params' => [], 'http' => 'GET'];
            foreach ([1, 2] as $spot) {
                $expectedCalls[] = ['method' => 'spots.getTableHallTables', 'params' => [
                    'spot_id' => $spot, 'without_deleted' => 0,
                ], 'http' => 'GET'];
            }
            $params = ['dateFrom' => $from, 'dateTo' => '20280229', 'include_products' => 'true', 'status' => 2];
            foreach ([[], ['next_tr' => 703], ['next_tr' => 704]] as $cursor) {
                $expectedCalls[] = ['method' => 'dash.getTransactions', 'params' => $params + $cursor, 'http' => 'GET'];
            }
        }
        self::assertSame($expectedCalls, $poster->calls);
    }

    public function testOtherPermissionsAndMalformedDatesDoNotReadPoster(): void
    {
        $poster = new ScriptedPoster();
        $server = self::server($poster);
        $other = new Caller('unrelated@example.test', 1, ['roma' => true, 'cashflow' => true], true);
        self::assertSame(-32602, self::call($server, 'banya_day_report', [], $other)['error']['code']);
        self::assertSame(-32602, self::call($server, 'banya_month_report', [], $other)['error']['code']);
        foreach ([
            ['banya_day_report', []],
            ['banya_day_report', ['date' => '2026-02-29']],
            ['banya_month_report', ['month' => '2026-13']],
            ['banya_month_report', ['month' => '0000-01']],
        ] as [$name, $args]) {
            self::assertTrue(self::call($server, $name, $args)['result']['isError']);
        }
        self::assertSame([], $poster->calls);
    }

    #[DataProvider('incompletePages')]
    public function testIncompleteOrCyclicVendorPageFailsInsteadOfReturningPartialTotals(array $page): void
    {
        $poster = self::poster(static fn (array $params): array => match ($params['next_tr'] ?? null) {
            null => [['transaction_id' => 21, 'table_id' => 13, 'payed_sum' => 100]],
            21 => [['transaction_id' => 22]],
            22 => $page,
        });
        $result = self::call(self::server($poster), 'banya_day_report', ['date' => '2026-12-01'])['result'];
        self::assertTrue($result['isError']);
        self::assertStringNotContainsString('private upstream marker', $result['content'][0]['text']);
        self::assertCount(3, $poster->callsTo('dash.getTransactions'));
    }

    public static function incompletePages(): array
    {
        return [
            'malformed response' => [['error' => 'private upstream marker']],
            'missing cursor' => [[['payed_sum' => 1]]],
            'invalid non-final row' => [[['transaction_id' => 'invalid'], ['transaction_id' => 23]]],
            'earlier cursor' => [[['transaction_id' => 21]]],
        ];
    }

    public function testPaginationLimitDoesNotReturnPartialTotals(): void
    {
        $poster = self::poster(static fn (array $params): array => [[
            'transaction_id' => ($params['next_tr'] ?? 0) + 1, 'table_id' => 13, 'payed_sum' => 100,
        ]]);
        $result = self::call(self::server($poster), 'banya_day_report', ['date' => '2026-12-01'])['result'];
        self::assertTrue($result['isError']);
        self::assertCount(20000, $poster->callsTo('dash.getTransactions'));
    }

    public function testBudgetIncludesMetadataAndStopsBeforeStartingAnotherPage(): void
    {
        $clock = 0;
        $poster = self::poster(static function () use (&$clock): array {
            $clock += 7_000_000_000;
            return [['transaction_id' => 21, 'table_id' => 13, 'payed_sum' => 100]];
        });
        $poster->responses['menu.getProducts'] = static function () use (&$clock): array {
            $clock += 9_000_000_000;
            return [];
        };
        $now = static function () use (&$clock): int { return $clock; };

        $result = self::call(self::server($poster, $now), 'banya_month_report', ['month' => '2026-12'])['result'];
        self::assertTrue($result['isError']);
        self::assertStringContainsString('Не хватило времени', $result['content'][0]['text']);
        self::assertCount(1, $poster->callsTo('dash.getTransactions'));
    }

    public function testNoResultIsReturnedIfTheBudgetExpiresDuringTheLastRequest(): void
    {
        $clock = 0;
        $poster = self::poster(static function (array $params) use (&$clock): array {
            if (!isset($params['next_tr'])) {
                $clock += 14_000_000_000;
                return [['transaction_id' => 21, 'table_id' => 13, 'payed_sum' => 100]];
            }
            $clock += 16_000_000_000;
            return [];
        });
        $now = static function () use (&$clock): int { return $clock; };

        $result = self::call(self::server($poster, $now), 'banya_day_report', ['date' => '2026-12-01'])['result'];
        self::assertTrue($result['isError']);
        self::assertStringContainsString('Не хватило времени', $result['content'][0]['text']);
        self::assertCount(2, $poster->callsTo('dash.getTransactions'));
    }

    public function testLegacyPeriodTotalsStillReadsOneBatchAndKeepsFetchedCount(): void
    {
        $poster = self::poster(static fn (): array => [
            ['transaction_id' => 701, 'table_id' => 13, 'payed_sum' => 100],
            ['transaction_id' => 702, 'table_id' => 19, 'payed_sum' => 700],
        ]);
        require_once dirname(__DIR__, 3) . '/banya/Model.php';
        $disabledClock = static fn (): int => throw new \LogicException('The legacy report does not use a clock');
        self::assertSame(['checks' => 1, 'sum_minor' => 100, 'hookah_minor' => 0, 'without_minor' => 100, 'fetched' => 2],
            (new Model($poster, $disabledClock))->periodTotals('2026-12-01', '2026-12-31'));
        self::assertCount(1, $poster->callsTo('dash.getTransactions'));
    }

    private static function poster(\Closure $pages): ScriptedPoster
    {
        return new ScriptedPoster([
            'menu.getProducts' => [['product_id' => 7, 'menu_category_id' => 47], ['product_id' => 8, 'menu_category_id' => 1]],
            'access.getSpots' => [['spot_id' => 2], ['spot_id' => 1], ['spot_id' => 2]],
            'spots.getTableHallTables' => static fn (array $params): array => match ($params['spot_id']) {
                1 => [['table_id' => 13, 'table_hall_id' => 9], ['table_id' => 19, 'hall_id' => 12]],
                2 => [],
            },
            'dash.getTransactions' => $pages,
        ]);
    }

    private static function server(ScriptedPoster $poster, ?\Closure $clock = null): McpServer
    {
        $container = (new ContainerBuilder())
            ->addDefinitions(require dirname(__DIR__, 3) . '/src/Bootstrap/container.php')
            ->build();
        $container->set(PosterApiProviderInterface::class, $poster);
        if ($clock !== null) {
            require_once dirname(__DIR__, 3) . '/banya/Model.php';
            $container->set(Model::class, new Model($poster, $clock));
        }
        return new McpServer($container->get(ToolRegistry::class), new FakeLog(), new NullLogger());
    }

    private static function report(McpServer $server, string $name, array $args): array
    {
        $result = self::call($server, $name, $args)['result'];
        self::assertFalse($result['isError']);
        return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
    }

    private static function call(McpServer $server, string $name, array $args, ?Caller $caller = null): array
    {
        return $server->handle([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $args],
        ], $caller ?? new Caller('banya@example.test', 2, ['banya' => true]));
    }
}
