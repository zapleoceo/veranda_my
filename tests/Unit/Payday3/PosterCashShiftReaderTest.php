<?php

declare(strict_types=1);

namespace Tests\Unit\Payday3;

use App\Payday3\Services\PosterCashShiftReader;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;
use UnexpectedValueException;

final class PosterCashShiftReaderTest extends TestCase
{
    public function test_shift_uses_exact_endpoint_and_projects_only_known_fields(): void
    {
        $poster = new ScriptedPoster(['finance.getCashShift' => [
            'cash_shift_id' => '42', 'spot_id' => '2', 'timestart' => '1700000000000', 'timeend' => 0,
            'amount_start' => '123400', 'amount_end' => '0', 'amount_debit' => '12000.00',
            'amount_sell_cash' => 23100, 'amount_sell_card' => [], 'amount_collection' => -8500,
            'comment' => 'unrelated', 'user_id_start' => 99,
        ]]);

        $this->assertSame([
            'cash_shift_id' => 42, 'spot_id' => 2, 'timestart' => 1700000000000, 'timeend' => 0,
            'amount_start_vnd' => 1234, 'amount_end_vnd' => 0, 'amount_debit_vnd' => 120,
            'amount_sell_cash_vnd' => 231, 'amount_sell_card_vnd' => null,
            'amount_credit_vnd' => null, 'amount_collection_vnd' => -85,
        ], (new PosterCashShiftReader($poster))->getShift(42));
        $this->assertSame([
            ['method' => 'finance.getCashShift', 'params' => ['cash_shift_id' => 42], 'http' => 'GET'],
        ], $poster->calls);
    }

    public function test_transaction_uses_exact_endpoint_and_leaves_undocumented_amount_unknown(): void
    {
        $poster = new ScriptedPoster(['finance.getCashShiftTransaction' => [
            'shift_tr_id' => '57', 'shift_id' => 42, 'time' => 1700000000000, 'type' => '3',
            'tr_amount' => '12500', 'user_id' => 5, 'comment' => 'unrelated', 'is_fiscal' => '0',
        ]]);

        $this->assertSame([
            'cash_shift_transaction_id' => 57, 'cash_shift_id' => 42, 'time' => 1700000000000,
            'type' => 3, 'is_fiscal' => false, 'amount_vnd' => null,
        ], (new PosterCashShiftReader($poster))->getTransaction(57));
        $this->assertSame([
            ['method' => 'finance.getCashShiftTransaction', 'params' => ['cash_shift_transaction_id' => 57],
                'http' => 'GET'],
        ], $poster->calls);
    }

    public function test_empty_and_deleted_records_are_absent(): void
    {
        $poster = new ScriptedPoster([
            'finance.getCashShift' => null,
            'finance.getCashShiftTransaction' => ['shift_tr_id' => 57, 'delete' => '1'],
        ]);
        $reader = new PosterCashShiftReader($poster);

        $this->assertNull($reader->getShift(42));
        $this->assertNull($reader->getTransaction(57));
        $poster->responses['finance.getCashShift'] = [];
        $poster->responses['finance.getCashShiftTransaction'] = ['response' => null];
        $this->assertNull($reader->getShift(42));
        $this->assertNull($reader->getTransaction(57));
    }

    public static function nonPositiveIds(): iterable
    {
        yield 'zero shift' => ['getShift', 0];
        yield 'negative transaction' => ['getTransaction', -1];
    }

    #[DataProvider('nonPositiveIds')]
    public function test_nonpositive_id_is_rejected_before_a_poster_call(string $method, int $id): void
    {
        $poster = new ScriptedPoster();

        $this->expectException(InvalidArgumentException::class);
        try {
            (new PosterCashShiftReader($poster))->$method($id);
        } finally {
            $this->assertSame([], $poster->calls);
        }
    }

    public static function invalidShiftRecords(): iterable
    {
        yield 'different id' => [['cash_shift_id' => 43]];
        yield 'missing id' => [['error' => 'Unexpected payload']];
        yield 'malformed id' => [['cash_shift_id' => '42x']];
        yield 'non-object' => [true];
    }

    #[DataProvider('invalidShiftRecords')]
    public function test_unexpected_response_fails_closed(mixed $record): void
    {
        $poster = new ScriptedPoster(['finance.getCashShift' => $record]);
        $this->expectException(UnexpectedValueException::class);
        (new PosterCashShiftReader($poster))->getShift(42);
    }

    public function test_poster_error_propagates(): void
    {
        $poster = new ScriptedPoster([
            'finance.getCashShiftTransaction' => static fn() => throw new RuntimeException('Poster unavailable'),
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Poster unavailable');
        (new PosterCashShiftReader($poster))->getTransaction(57);
    }
}
