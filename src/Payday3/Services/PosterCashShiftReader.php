<?php

declare(strict_types=1);

namespace App\Payday3\Services;

use App\Payday3\Contracts\PosterApiProviderInterface;
use App\Payday3\Domain\Money;
use InvalidArgumentException;
use UnexpectedValueException;

final class PosterCashShiftReader
{
    public function __construct(private readonly PosterApiProviderInterface $poster) {}

    /** @return array{cash_shift_id: int, spot_id: ?int, timestart: ?int, timeend: ?int,
     *     amount_start_vnd: ?int, amount_end_vnd: ?int, amount_debit_vnd: ?int,
     *     amount_sell_cash_vnd: ?int, amount_sell_card_vnd: ?int,
     *     amount_credit_vnd: ?int, amount_collection_vnd: ?int}|null
     */
    public function getShift(int $shiftId): ?array
    {
        $row = $this->read('finance.getCashShift', 'cash_shift_id', $shiftId, 'cash_shift_id');
        if ($row === null) return null;

        return [
            'cash_shift_id'          => $shiftId,
            'spot_id'                => self::integer($row['spot_id'] ?? null),
            'timestart'              => self::integer($row['timestart'] ?? null),
            'timeend'                => self::integer($row['timeend'] ?? null),
            'amount_start_vnd'       => self::vnd($row['amount_start'] ?? null),
            'amount_end_vnd'         => self::vnd($row['amount_end'] ?? null),
            'amount_debit_vnd'       => self::vnd($row['amount_debit'] ?? null),
            'amount_sell_cash_vnd'   => self::vnd($row['amount_sell_cash'] ?? null),
            'amount_sell_card_vnd'   => self::vnd($row['amount_sell_card'] ?? null),
            'amount_credit_vnd'      => self::vnd($row['amount_credit'] ?? null),
            'amount_collection_vnd' => self::vnd($row['amount_collection'] ?? null),
        ];
    }

    /** @return array{cash_shift_transaction_id: int, cash_shift_id: ?int, time: ?int,
     *     type: ?int, is_fiscal: ?bool, amount_vnd: null}|null
     */
    public function getTransaction(int $transactionId): ?array
    {
        $row = $this->read(
            'finance.getCashShiftTransaction', 'cash_shift_transaction_id', $transactionId, 'shift_tr_id',
        );
        if ($row === null || self::integer($row['delete'] ?? null) === 1) return null;

        return [
            'cash_shift_transaction_id' => $transactionId,
            'cash_shift_id'             => self::integer($row['shift_id'] ?? null),
            'time'                      => self::integer($row['time'] ?? null),
            'type'                      => self::integer($row['type'] ?? null),
            'is_fiscal'                 => match (self::integer($row['is_fiscal'] ?? null)) {
                0 => false,
                1 => true,
                default => null,
            },
            // The single-transaction documentation does not state the scale of tr_amount.
            'amount_vnd' => null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function read(string $method, string $argument, int $id, string $idField): ?array
    {
        if ($id <= 0) throw new InvalidArgumentException("Invalid {$argument}");

        $row = $this->poster->client()->request($method, [$argument => $id]);
        // PosterAPI unwraps response values other than null.
        if ($row === null || $row === [] || $row === ['response' => null]) return null;
        if (!is_array($row) || self::integer($row[$idField] ?? null) !== $id) {
            throw new UnexpectedValueException('Poster returned an invalid cash shift record.');
        }

        return $row;
    }

    private static function integer(mixed $value): ?int
    {
        if (is_int($value)) return $value;
        if (!is_string($value)) return null;

        $integer = filter_var($value, FILTER_VALIDATE_INT);
        return $integer === false ? null : $integer;
    }

    private static function vnd(mixed $value): ?int
    {
        return is_numeric($value) && abs((float)$value) < PHP_INT_MAX ? Money::posterMinorToVnd($value) : null;
    }
}
