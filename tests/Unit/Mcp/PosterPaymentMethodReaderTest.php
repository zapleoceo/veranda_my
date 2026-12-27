<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Caller;
use App\Mcp\Domain\ToolError;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\PaydayTools;
use App\Payday3\Contracts\PosterRepositoryInterface;
use App\Payday3\Domain\DateRange;
use App\Payday3\Domain\PosterTransaction;
use App\Payday3\Services\PosterPaymentMethodReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;

final class PosterPaymentMethodReaderTest extends TestCase
{
    public function testListIntersectsBothFilteredGetsWithVisibleCheckIds(): void
    {
        $range = DateRange::of('2026-12-23', '2026-12-26');
        $poster = new ScriptedPoster([
            'settings.getPaymentMethods' => static fn (array $params): array => $params['payment_type'] === 2
                ? [
                    ['payment_method_id' => '12', 'title' => ' Card ', 'money_type' => '2', 'payment_type' => '2',
                        'icon' => 'not returned', 'color' => 'not returned', 'percents_acquiring' => [['spot_id' => 1]]],
                    ['payment_method_id' => 17, 'title' => 'Wrong money type', 'money_type' => '2x', 'payment_type' => 2],
                    ['payment_method_id' => 18, 'title' => 'Wrong batch', 'money_type' => 2, 'payment_type' => 7],
                    ['payment_method_id' => 99, 'title' => 'Outside checks', 'money_type' => 2, 'payment_type' => 2],
                ]
                : [
                    ['payment_method_id' => 9, 'title' => 'Custom', 'money_type' => 2, 'payment_type' => 7],
                    ['payment_method_id' => 0, 'title' => 'Zero ID', 'money_type' => 2, 'payment_type' => 7],
                ],
        ]);
        $reader = new PosterPaymentMethodReader($poster, $this->checks($range, [0, -2, 12, 12, 9, 17, 18]));

        self::assertSame([
            ['payment_method_id' => 9, 'title' => 'Custom'],
            ['payment_method_id' => 12, 'title' => 'Card'],
        ], $reader->list($range));
        self::assertSame([
            ['method' => 'settings.getPaymentMethods', 'params' => ['money_type' => 2, 'payment_type' => 2], 'http' => 'GET'],
            ['method' => 'settings.getPaymentMethods', 'params' => ['money_type' => 2, 'payment_type' => 7], 'http' => 'GET'],
        ], $poster->calls);
    }

    public function testEmptyVisibleScopeSkipsPoster(): void
    {
        $range = DateRange::of('2026-12-26', '2026-12-26');
        $poster = new ScriptedPoster();
        $reader = new PosterPaymentMethodReader($poster, $this->checks($range, [0, -1]));

        self::assertSame([], $reader->list($range));
        self::assertSame([], $poster->calls);
    }

    public function testDetailOutsideVisibleChecksDoesNotCallPoster(): void
    {
        $range = DateRange::of('2026-12-26', '2026-12-27');
        $poster = new ScriptedPoster();
        $reader = new PosterPaymentMethodReader($poster, $this->checks($range, [17]));

        self::assertNull($reader->detail($range, 9));
        self::assertSame([], $poster->calls);
    }

    public function testDetailUsesOnlyTheExactDocumentedGetAndSafeFields(): void
    {
        $range = DateRange::of('2026-12-26', '2026-12-26');
        $poster = new ScriptedPoster(['settings.getPaymentMethod' => [
            'payment_method_id' => '9', 'title' => ' Card ', 'money_type' => '2', 'payment_type' => '7',
            'color' => 'not returned', 'percents_acquiring' => [['percent_acquiring' => 1]],
        ]]);
        $reader = new PosterPaymentMethodReader($poster, $this->checks($range, [9]));

        self::assertSame(['payment_method_id' => 9, 'title' => 'Card'], $reader->detail($range, 9));
        self::assertSame([
            ['method' => 'settings.getPaymentMethod', 'params' => ['payment_method_id' => 9], 'http' => 'GET'],
        ], $poster->calls);
    }

    public function testDetailDiscardsMethodOutsideCardAndCustomTypes(): void
    {
        $range = DateRange::of('2026-12-26', '2026-12-26');
        $poster = new ScriptedPoster(['settings.getPaymentMethod' => [
            'payment_method_id' => 9, 'title' => 'Deposit', 'money_type' => 2, 'payment_type' => 5,
        ]]);

        self::assertNull((new PosterPaymentMethodReader($poster, $this->checks($range, [9])))->detail($range, 9));
    }

    public function testDetailRejectsDifferentIdEvenWhenItIsAlsoVisible(): void
    {
        $range = DateRange::of('2026-12-26', '2026-12-26');
        $poster = new ScriptedPoster(['settings.getPaymentMethod' => [
            'payment_method_id' => 17, 'title' => 'Other', 'money_type' => 2, 'payment_type' => 2,
        ]]);
        $reader = new PosterPaymentMethodReader($poster, $this->checks($range, [9, 17]));

        $this->expectException(\UnexpectedValueException::class);
        $reader->detail($range, 9);
    }

    public static function invalidExactArguments(): iterable
    {
        yield 'missing ID' => [[]];
        yield 'empty ID' => [['payment_method_id' => '']];
        yield 'zero ID' => [['payment_method_id' => 0]];
    }

    #[DataProvider('invalidExactArguments')]
    public function testExactToolRejectsInvalidIdBeforeServiceLookup(array $arguments): void
    {
        $tools = new PaydayTools(static fn () => throw new \LogicException('Unexpected service lookup.'));
        $caller = new Caller('catalog-probe@example.invalid', 1, ['payday' => true]);
        $tool = (new ToolRegistry([$tools]))->find('payday_payment_method', $caller);
        self::assertNotNull($tool);

        $this->expectException(ToolError::class);
        ($tool->handler)(new Args($arguments), $caller);
    }

    /** @param list<int> $ids */
    private function checks(DateRange $range, array $ids): PosterRepositoryInterface
    {
        $repository = $this->createMock(PosterRepositoryInterface::class);
        $repository->expects($this->once())->method('listClosedInRange')->with($range)->willReturn(
            array_map(static fn (int $id): PosterTransaction => PosterTransaction::fromRow([
                'poster_payment_method_id' => $id,
            ]), $ids),
        );
        return $repository;
    }
}
