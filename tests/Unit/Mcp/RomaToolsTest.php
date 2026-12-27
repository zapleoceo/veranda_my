<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Domain\Caller;
use App\Mcp\Services\McpServer;
use App\Mcp\Services\ToolRegistry;
use App\Payday3\Contracts\PosterApiProviderInterface;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;

require_once __DIR__ . '/Fakes.php';

final class RomaToolsTest extends TestCase
{
    public function testReadOnlyRomaTokenUsesExistingReportProjection(): void
    {
        $poster = new ScriptedPoster(['dash.getProductsSales' => [
            ['category_id' => '47', 'product_name' => 'Чаша', 'count' => '1',
                'price' => '30000', 'product_sum' => '30000', 'discount' => '1000', 'payed_sum' => '29000',
                'product_profit' => '10000', 'product_id' => '107'],
            ['category_id' => '47', 'product_name' => 'Чаша', 'count' => '2',
                'price' => '30000', 'product_sum' => '60000', 'discount' => '2000', 'payed_sum' => '58000'],
            ['category_id' => '52', 'product_name' => 'Другая категория', 'count' => '5',
                'product_sum' => '500000', 'payed_sum' => '500000'],
        ]]);
        $answer = self::call(self::server($poster), new Caller('roma@example.test', 1, ['roma' => true]), [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'category_id' => 52,
        ])['result'];

        self::assertFalse($answer['isError']);
        $report = json_decode($answer['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['date_from', 'date_to', 'category_id', 'items', 'totals', 'roma'], array_keys($report));
        self::assertSame('2026-12-01', $report['date_from']);
        self::assertSame('2026-12-31', $report['date_to']);
        self::assertSame(47, $report['category_id']);
        self::assertSame([[
            'product_name' => 'Чаша',
            'count' => '3',
            'price' => '300',
            'price_minor' => 30000,
            'discount' => '30',
            'discount_minor' => 3000,
            'payed_sum' => '870',
            'payed_minor' => 87000,
            'sum' => '900',
            'sum_minor' => 90000,
        ]], $report['items']);
        self::assertSame(90000, $report['totals']['sum_minor']);
        self::assertSame(56550, $report['roma']['sum_minor']);
        self::assertSame([[
            'method' => 'dash.getProductsSales',
            'params' => ['date_from' => '20261201', 'date_to' => '20261231'],
            'http' => 'GET',
        ]], $poster->calls);
    }

    public function testOtherRightsAndInvalidRangesDoNotReadPoster(): void
    {
        $poster = new ScriptedPoster();
        $server = self::server($poster);
        $other = new Caller('cashflow@example.test', 1, ['cashflow' => true], true);
        self::assertSame(-32602, self::call($server, $other, [])['error']['code']);

        $roma = new Caller('roma@example.test', 2, ['roma' => true]);
        foreach ([
            ['date_from' => '2026-02-30'],
            ['date_from' => '2026-12-01', 'date_to' => '2027-01-01'],
        ] as $arguments) {
            self::assertTrue(self::call($server, $roma, $arguments)['result']['isError']);
        }
        self::assertSame([], $poster->calls);
    }

    private static function server(ScriptedPoster $poster): McpServer
    {
        $container = (new ContainerBuilder())
            ->addDefinitions(require dirname(__DIR__, 3) . '/src/Bootstrap/container.php')
            ->build();
        $container->set(PosterApiProviderInterface::class, $poster);
        return new McpServer($container->get(ToolRegistry::class), new FakeLog(), new NullLogger());
    }

    private static function call(McpServer $server, Caller $caller, array $arguments): array
    {
        return $server->handle([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'roma_product_sales', 'arguments' => $arguments],
        ], $caller);
    }
}
