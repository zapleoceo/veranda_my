<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Caller;
use App\Mcp\Domain\ToolError;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\ZaparaTools;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;

require_once dirname(__DIR__, 3) . '/api/poster/zapara/Model.php';

final class ZaparaToolsTest extends TestCase
{
    public function testDayProjectsHourlyAggregatesOnly(): void
    {
        $poster = new ScriptedPoster();
        $model = new class ($poster) extends \ApiPosterZaparaModel {
            protected function fetchDayInitialParallel(string $date): array
            {
                return [
                    [['workshop_id' => 1, 'workshop_name' => 'Бар'], ['workshop_id' => 2, 'workshop_name' => 'Горячий цех']],
                    [['product_id' => 10, 'workshop' => 1], ['product_id' => 11, 'workshop' => 2]],
                    [[
                        'transaction_id' => 5, 'date_start' => strtotime('2026-12-01 10:30:00 +07:00') * 1000,
                        'client_phone' => 'private',
                        'products' => [['product_id' => 10, 'count' => '2'], ['product_id' => 11, 'count' => 1]],
                    ]],
                ];
            }
        };
        $result = $this->call($model, 'zapara_day', ['date' => '2026-12-01']);

        self::assertSame(['date', 'day_of_week', 'checks_by_hour', 'dishes_by_hour', 'bar_dishes_by_hour',
            'kitchen_dishes_by_hour', 'totals'], array_keys($result));
        self::assertSame(2, $result['day_of_week']);
        self::assertSame(1, $result['checks_by_hour'][10]);
        self::assertSame(2, $result['bar_dishes_by_hour'][10]);
        self::assertSame(1, $result['kitchen_dishes_by_hour'][10]);
        self::assertSame(['checks' => 1, 'dishes' => 3, 'bar_dishes' => 2, 'kitchen_dishes' => 1], $result['totals']);
    }

    public function testRangeCountsChecksByWeekdayAndHour(): void
    {
        $poster = new ScriptedPoster(['dash.getTransactions' => static fn (array $params): array => isset($params['next_tr'])
            ? []
            : [['transaction_id' => 5, 'date_start' => strtotime('2026-12-01 10:30:00 +07:00') * 1000]]]);
        $result = $this->call(new \ApiPosterZaparaModel($poster), 'zapara_range',
            ['date_from' => '2026-12-01', 'date_to' => '2026-12-31']);

        self::assertSame(1, $result['total_checks']);
        self::assertSame(1, $result['checks_by_weekday_and_hour'][2][10]);
        self::assertSame('2026-12-31', $result['date_to']);
    }

    public function testDayNeedsADateAndOnlyTheZaparaRightOpensTheTools(): void
    {
        $poster = new ScriptedPoster();
        $registry = new ToolRegistry([new ZaparaTools(static fn () => new \ApiPosterZaparaModel($poster))]);
        $other = new Caller('x@example.com', 1, ['admin' => true, 'banya' => true], true);
        self::assertNull($registry->find('zapara_day', $other));
        self::assertNull($registry->find('zapara_range', $other));

        try {
            $this->call(new \ApiPosterZaparaModel($poster), 'zapara_day', []);
            self::fail('Дата обязательна.');
        } catch (ToolError) {
            self::assertSame([], $poster->calls);
        }
    }

    private function call(\ApiPosterZaparaModel $model, string $name, array $args): array
    {
        $caller = new Caller('x@example.com', 1, ['zapara' => true]);
        $tool = (new ToolRegistry([new ZaparaTools(static fn () => $model)]))->find($name, $caller);
        self::assertNotNull($tool);
        return ($tool->handler)(new Args($args), $caller);
    }
}
