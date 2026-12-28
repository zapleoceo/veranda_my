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
            null => [['transaction_id' => 21, 'table_id' => 13, 'payed_sum' => 100, 'products' => []]],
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
            'transaction_id' => ($params['next_tr'] ?? 0) + 1, 'table_id' => 13, 'payed_sum' => 100, 'products' => [],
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
            return [['transaction_id' => 21, 'table_id' => 13, 'payed_sum' => 100, 'products' => []]];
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
                return [['transaction_id' => 21, 'table_id' => 13, 'payed_sum' => 100, 'products' => []]];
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

    public function testTableListProjectsBanyaTablesAndAddsTheExistingExceptionOnce(): void
    {
        $poster = self::tablePoster();
        self::assertSame(['tables' => [
            ['table_id' => 13, 'table_num' => '5', 'table_title' => 'Стол 5'],
            ['table_id' => 24, 'table_num' => '', 'table_title' => 'История'],
            ['table_id' => 141, 'table_num' => '141', 'table_title' => '141'],
        ]], self::report(self::server($poster), 'banya_tables_list', []));
        self::assertSame(self::tableMetadataCalls(), $poster->calls);

        $poster = new ScriptedPoster([
            'access.getSpots' => [],
            'spots.getTableHallTables' => [['table_id' => 141, 'hall_id' => 9, 'table_num' => 'VIP', 'table_title' => 'VIP']],
        ]);
        self::assertSame(['tables' => [['table_id' => 141, 'table_num' => 'VIP', 'table_title' => 'VIP']]],
            self::report(self::server($poster), 'banya_tables_list', []));
        self::assertSame([self::tableMetadataCalls()[1]], $poster->callsTo('spots.getTableHallTables'));
    }

    #[DataProvider('allowedTableIds')]
    public function testAllowedTableReportChecksAllPagesAndReturnsOnlyTotals(int $tableId): void
    {
        $row = [
            'transaction_id' => '21', 'table_id' => (string) $tableId, 'payed_sum' => 1000, 'client_phone' => 'private',
            'products' => [['product_id' => 7, 'payed_sum' => 200]],
        ];
        $poster = self::tablePoster(static fn (array $params): array => match ($params['next_tr'] ?? null) {
            null => [$row],
            21 => [$row, ['transaction_id' => 22, 'table_id' => $tableId, 'sum' => 500, 'products' => []]],
            22 => [],
        });
        self::assertSame([
            'table_id' => $tableId, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31',
            'totals' => ['checks' => 2, 'sum_minor' => 1500, 'hookah_sum_minor' => 200, 'without_hookah_sum_minor' => 1300],
        ], self::report(self::server($poster), 'banya_table_report', self::tableArguments($tableId)));
        $params = ['dateFrom' => '20261201', 'dateTo' => '20261231', 'include_products' => 'true', 'status' => 2, 'table_id' => $tableId];
        self::assertSame(array_merge(self::tableMetadataCalls(), [
            ['method' => 'menu.getProducts', 'params' => [], 'http' => 'GET'],
            ['method' => 'dash.getTransactions', 'params' => $params, 'http' => 'GET'],
            ['method' => 'dash.getTransactions', 'params' => $params + ['next_tr' => 21], 'http' => 'GET'],
            ['method' => 'dash.getTransactions', 'params' => $params + ['next_tr' => 22], 'http' => 'GET'],
        ]), $poster->calls);
    }

    public static function allowedTableIds(): array
    {
        return ['hall table' => [13], 'existing exception' => [141]];
    }

    public function testUnrelatedPermissionAndInvalidArgumentsAreRejectedBeforeReadingPoster(): void
    {
        $poster = self::tablePoster();
        $server = self::server($poster);
        $other = new Caller('unrelated@example.test', 1, ['roma' => true, 'cashflow' => true], true);
        self::assertSame(-32602, self::call($server, 'banya_tables_list', [], $other)['error']['code']);
        self::assertSame(-32602, self::call($server, 'banya_table_report', self::tableArguments(13), $other)['error']['code']);
        foreach ([
            ['table_id' => 0] + self::tableArguments(13),
            ['date_from' => '2027-01-01'] + self::tableArguments(13),
            ['date_to' => '2027-01-01'] + self::tableArguments(13),
            ['date_to' => ''] + self::tableArguments(13),
        ] as $args) {
            self::assertTrue(self::call($server, 'banya_table_report', $args)['result']['isError']);
        }
        self::assertSame([], $poster->calls);
    }

    public function testOutOfScopeTableIsRejectedBeforeReadingProductsOrChecks(): void
    {
        $poster = self::tablePoster();
        $result = self::call(self::server($poster), 'banya_table_report', self::tableArguments(19))['result'];
        self::assertTrue($result['isError']);
        self::assertSame(self::tableMetadataCalls(), $poster->calls);
    }

    #[DataProvider('wrongTransactionTables')]
    public function testUnexpectedTableOnLaterPageFailsWithoutPartialTotals(array $unexpected): void
    {
        $poster = self::tablePoster(static fn (array $params): array => match ($params['next_tr'] ?? null) {
            null => [['transaction_id' => 21, 'table_id' => 13, 'payed_sum' => 100, 'products' => []]],
            21 => [
                ['transaction_id' => 21, 'payed_sum' => 700] + $unexpected,
                ['transaction_id' => 22, 'table_id' => 13, 'payed_sum' => 200, 'products' => []],
            ],
        });
        $result = self::call(self::server($poster), 'banya_table_report', self::tableArguments(13))['result'];
        self::assertTrue($result['isError']);
        self::assertCount(2, $poster->callsTo('dash.getTransactions'));
    }

    public static function wrongTransactionTables(): array
    {
        return [
            'another listed table' => [['table_id' => 24]],
            'no table' => [[]],
            'malformed table' => [['table_id' => '13other']],
        ];
    }

    #[DataProvider('incompleteProducts')]
    public function testMcpReportsRejectIncompleteProductsOnAPaidCheck(array $fields): void
    {
        foreach ([
            ['banya_day_report', ['date' => '2026-12-01']],
            ['banya_month_report', ['month' => '2026-12']],
            ['banya_table_report', self::tableArguments(13)],
        ] as [$tool, $args]) {
            $poster = self::tablePoster(static fn (array $params): array => match ($params['next_tr'] ?? null) {
                null => [['transaction_id' => 21, 'table_id' => 13, 'payed_sum' => 100, 'products' => []]],
                21 => [['transaction_id' => 22, 'table_id' => 13, 'payed_sum' => 200] + $fields],
            });
            $result = self::call(self::server($poster), $tool, $args)['result'];
            self::assertTrue($result['isError']);
            self::assertStringContainsString('товаров', $result['content'][0]['text']);
            self::assertCount(2, $poster->callsTo('dash.getTransactions'));
        }
    }

    public static function incompleteProducts(): array
    {
        return [
            'missing' => [[]],
            'null' => [['products' => null]],
            'object' => [['products' => ['row' => ['product_id' => 7]]]],
            'invalid item' => [['products' => [null]]],
        ];
    }

    public function testTableMembershipReadsShareTheReportTimeBudget(): void
    {
        $clock = 0;
        $poster = self::tablePoster();
        $poster->responses['access.getSpots'] = static function () use (&$clock): array {
            $clock += 8_000_000_000;
            return [['spot_id' => 1]];
        };
        $poster->responses['spots.getTableHallTables'] = static function () use (&$clock): array {
            $clock += 8_000_000_000;
            return [['table_id' => 13, 'hall_id' => 9]];
        };
        $now = static function () use (&$clock): int { return $clock; };
        $result = self::call(self::server($poster, $now), 'banya_table_report', self::tableArguments(13))['result'];
        self::assertTrue($result['isError']);
        self::assertStringContainsString('Не хватило времени', $result['content'][0]['text']);
        self::assertSame(array_slice(self::tableMetadataCalls(), 0, 2), $poster->calls);
    }

    public function testCheckListMatchesTheTotalsAndHidesGuestData(): void
    {
        $poster = self::tablePoster(static fn (array $params): array => match ($params['next_tr'] ?? null) {
            null => [[
                'transaction_id' => 22, 'table_id' => 13, 'payed_sum' => 1000, 'spot_id' => 1, 'table_name' => '5',
                'name' => 'Официант', 'date_close_date' => '2026-12-02 12:00:00', 'receipt_number' => 8,
                'client_id' => 9, 'client_phone' => 'private', 'comment' => 'private',
                'products' => [['product_id' => 7, 'payed_sum' => 200]],
            ], [
                'transaction_id' => 23, 'table_id' => 19, 'payed_sum' => 700, 'products' => [],
            ]],
            23 => [['transaction_id' => 24, 'table_id' => 141, 'sum' => 500, 'products' => [],
                'date_close_date' => '2026-12-01 10:00:00'], [
                'transaction_id' => 25, 'table_id' => 141, 'sum' => 300, 'products' => [],
                'date_start' => 1796095800000]],
            25 => [],
        });
        $poster->responses['spots.getTableHallTables'] = [['table_id' => 13, 'hall_id' => 9]];
        $result = self::report(self::server($poster), 'banya_checks', ['date_from' => '2026-12-01', 'date_to' => '2026-12-02']);

        self::assertSame([
            'date_from' => '2026-12-01', 'date_to' => '2026-12-02',
            'checks' => [
                ['transaction_id' => 25, 'receipt_number' => '25', 'closed_at' => null, 'spot_id' => 0,
                    'table_id' => 141, 'table_name' => '141', 'waiter' => '', 'sum_minor' => 300, 'hookah_sum_minor' => 0],
                ['transaction_id' => 24, 'receipt_number' => '24', 'closed_at' => '2026-12-01 10:00:00', 'spot_id' => 0,
                    'table_id' => 141, 'table_name' => '141', 'waiter' => '', 'sum_minor' => 500, 'hookah_sum_minor' => 0],
                ['transaction_id' => 22, 'receipt_number' => '8', 'closed_at' => '2026-12-02 12:00:00', 'spot_id' => 1,
                    'table_id' => 13, 'table_name' => '5', 'waiter' => 'Официант', 'sum_minor' => 1000, 'hookah_sum_minor' => 200],
            ],
        ], $result);
    }

    private static function tablePoster(?\Closure $pages = null): ScriptedPoster
    {
        $poster = self::poster($pages ?? static fn (): array => []);
        $poster->responses['spots.getTableHallTables'] = static fn (array $params): array => match ($params['spot_id']) {
            1 => [
                ['table_id' => '13', 'hall_id' => '9', 'table_num' => '5', 'table_title' => 'Стол 5', 'spot_id' => 1],
                ['table_id' => '19', 'hall_id' => 2, 'table_title' => 'Чужой'],
                ['table_id' => '20', 'table_title' => 'Зал отсутствует'],
            ],
            2 => [
                ['table_id' => 13, 'hall_id' => 9, 'table_title' => 'Дубликат'],
                ['table_id' => 24, 'hall_id' => 9, 'table_title' => 'История', 'deleted' => 1],
            ],
        };
        return $poster;
    }

    private static function tableArguments(int $tableId): array
    {
        return ['table_id' => $tableId, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31'];
    }

    private static function tableMetadataCalls(): array
    {
        return [
            ['method' => 'access.getSpots', 'params' => [], 'http' => 'GET'],
            ['method' => 'spots.getTableHallTables', 'params' => ['spot_id' => 1, 'hall_id' => 9, 'without_deleted' => 0], 'http' => 'GET'],
            ['method' => 'spots.getTableHallTables', 'params' => ['spot_id' => 2, 'hall_id' => 9, 'without_deleted' => 0], 'http' => 'GET'],
        ];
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
