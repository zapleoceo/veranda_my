<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Caller;
use App\Mcp\Domain\ToolError;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\ZaparaTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;

require_once dirname(__DIR__, 3) . '/api/poster/zapara/Model.php';

final class ZaparaToolsTest extends TestCase
{
    public function testDayProjectsHourlyAggregatesOnly(): void
    {
        $poster = self::poster([[
            'transaction_id' => 5, 'date_start' => strtotime('2026-12-01 10:30:00 +07:00') * 1000,
            'client_phone' => 'private',
            'products' => [['product_id' => 10, 'count' => '2'], ['product_id' => 11, 'count' => 1]],
        ]]);
        $model = new \ApiPosterZaparaModel($poster);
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

    #[DataProvider('brokenPages')]
    public function testBrokenOrRepeatedPagesFailInsteadOfReturningPartialTotals(mixed $second): void
    {
        $good = ['transaction_id' => 5, 'date_start' => 1796095800000, 'products' => []];
        foreach ([['zapara_day', ['date' => '2026-12-01']], ['zapara_range', ['date_from' => '2026-12-01']]] as [$name, $args]) {
            $poster = self::poster([$good], $second);
            try {
                $this->call(new \ApiPosterZaparaModel($poster), $name, $args);
                self::fail('Частичный итог выдан за полный.');
            } catch (\UnexpectedValueException) {
                self::assertCount(2, $poster->callsTo('dash.getTransactions'));
            }
        }
    }

    public static function brokenPages(): array
    {
        return [
            'not a list' => [['error' => 'private']],
            'null' => [null],
            'not a row' => [['row']],
            'no id' => [[['date_start' => 1796095800000, 'products' => []]]],
            'no open time' => [[['transaction_id' => 6, 'products' => []]]],
            'repeated cursor' => [[['transaction_id' => 5, 'date_start' => 1796095800000, 'products' => []]]],
        ];
    }

    public function testDayRejectsIncompleteProductsAndCatalogs(): void
    {
        $row = ['transaction_id' => 5, 'date_start' => 1796095800000];
        $broken = [self::poster([$row]), self::poster([$row + ['products' => [['count' => 1]]]])];
        $broken[] = $empty = self::poster([]);
        $empty->responses['menu.getProducts'] = [];
        foreach ($broken as $poster) {
            try {
                $this->call(new \ApiPosterZaparaModel($poster), 'zapara_day', ['date' => '2026-12-01']);
                self::fail('Неполные данные приняты.');
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTimeBudgetAndPageLimitStopTheRead(): void
    {
        $clock = 0;
        $pages = static function (array $params) use (&$clock): array {
            $clock += 14_000_000_000;
            return [['transaction_id' => ($params['next_tr'] ?? 0) + 1, 'date_start' => 1796095800000]];
        };
        $slow = new ScriptedPoster(['dash.getTransactions' => $pages]);
        $model = new \ApiPosterZaparaModel($slow, static function () use (&$clock): int { return $clock; });
        $this->assertStopped($model, 'Не хватило времени');
        self::assertCount(2, $slow->callsTo('dash.getTransactions'));

        $endless = new ScriptedPoster(['dash.getTransactions' => $pages]);
        $this->assertStopped(new \ApiPosterZaparaModel($endless, static fn (): int => 0), 'Слишком много чеков');
        self::assertCount(500, $endless->callsTo('dash.getTransactions'));
    }

    private function assertStopped(\ApiPosterZaparaModel $model, string $message): void
    {
        try {
            $this->call($model, 'zapara_range', ['date_from' => '2026-12-01']);
            self::fail($message);
        } catch (\DomainException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /** Первая страница чеков, затем $second (по умолчанию конец). */
    private static function poster(array $first, mixed $second = []): ScriptedPoster
    {
        return new ScriptedPoster([
            'menu.getWorkshops' => [['workshop_id' => 1, 'workshop_name' => 'Бар'], ['workshop_id' => 2, 'workshop_name' => 'Горячий цех']],
            'menu.getProducts' => [['product_id' => 10, 'workshop' => 1], ['product_id' => 11, 'workshop' => 2]],
            'dash.getTransactions' => static fn (array $params): mixed => isset($params['next_tr']) ? $second : $first,
        ]);
    }

    private function call(\ApiPosterZaparaModel $model, string $name, array $args): array
    {
        $caller = new Caller('x@example.com', 1, ['zapara' => true]);
        $tool = (new ToolRegistry([new ZaparaTools(static fn () => $model)]))->find($name, $caller);
        self::assertNotNull($tool);
        return ($tool->handler)(new Args($args), $caller);
    }
}
