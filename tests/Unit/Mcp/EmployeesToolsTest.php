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

final class EmployeesToolsTest extends TestCase
{
    public function testReadOnlyEmployeesTokenGetsOnlyRosterIdsAndHours(): void
    {
        $poster = new ScriptedPoster([
            'access.getEmployees' => [
                ['user_id' => '7', 'name' => 'Сотрудник', 'phone' => 'private'],
                ['user_id' => 8],
                ['user_id' => 9],
                ['user_id' => 10],
                ['user_id' => 11],
                ['user_id' => true],
                ['user_id' => 0],
                ['user_id' => '12bad'],
            ],
            'dash.getWaitersSales' => [
                ['user_id' => 7, 'worked_time' => '100.6', 'revenue' => 9000],
                ['user_id' => 8, 'worked_time' => 0],
                ['user_id' => 9, 'worked_time' => null, 'middle_time' => 180],
                ['user_id' => '11', 'workedTime' => '90'],
                ['user_id' => 99, 'worked_time' => 720],
                ['user_id' => '7bad', 'worked_time' => 720],
            ],
        ]);
        $answer = self::call(self::server($poster), self::employees(), [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ])['result'];

        self::assertFalse($answer['isError']);
        self::assertSame(['employees' => [
            ['user_id' => 7, 'worked_hours' => 1.68],
            ['user_id' => 8, 'worked_hours' => 0],
            ['user_id' => 9, 'worked_hours' => 0],
            ['user_id' => 10, 'worked_hours' => 0],
            ['user_id' => 11, 'worked_hours' => 1.5],
        ]], json_decode($answer['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame([
            ['method' => 'access.getEmployees', 'params' => [], 'http' => 'GET'],
            ['method' => 'dash.getWaitersSales', 'params' => ['dateFrom' => '20261201', 'dateTo' => '20261231'], 'http' => 'GET'],
        ], $poster->calls);
    }

    public function testOtherRightsAndInvalidRangesDoNotReadPoster(): void
    {
        $poster = new ScriptedPoster();
        $server = self::server($poster);
        $other = new Caller('other@example.test', 2, ['schedule' => true, 'payday' => true], true);
        self::assertSame(-32602, self::call($server, $other, [])['error']['code']);
        foreach ([
            ['date_from' => '2026-02-30'],
            ['date_from' => '2026-12-01', 'date_to' => '2027-01-01'],
        ] as $arguments) {
            self::assertTrue(self::call($server, self::employees(), $arguments)['result']['isError']);
        }
        self::assertSame([], $poster->calls);
    }

    public function testInvalidVendorReportDoesNotLookLikeZeroHours(): void
    {
        $poster = new ScriptedPoster([
            'access.getEmployees' => [['user_id' => 7]],
            'dash.getWaitersSales' => ['error' => 'external report unavailable'],
        ]);
        $answer = self::call(self::server($poster), self::employees(), ['date_from' => '2026-12-01'])['result'];
        self::assertTrue($answer['isError']);
        self::assertStringNotContainsString('external report unavailable', $answer['content'][0]['text']);
    }

    private static function employees(): Caller
    {
        return new Caller('employees@example.test', 1, ['employees' => true]);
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
            'params' => ['name' => 'employees_worked_hours', 'arguments' => $arguments],
        ], $caller);
    }
}
