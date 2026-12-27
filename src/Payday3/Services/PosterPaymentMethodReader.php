<?php

declare(strict_types=1);

namespace App\Payday3\Services;

use App\Payday3\Contracts\PosterApiProviderInterface;
use App\Payday3\Contracts\PosterRepositoryInterface;
use App\Payday3\Domain\DateRange;

/** Reads minimal payment method metadata for the existing Payday reconciliation. */
final class PosterPaymentMethodReader
{
    // The same card and custom payment types that PosterSyncService imports.
    private const MONEY_TYPE = 2;
    private const PAYMENT_TYPES = [2, 7];

    public function __construct(
        private readonly PosterApiProviderInterface $poster,
        private readonly PosterRepositoryInterface $checks,
    ) {}

    /**
     * @return list<array{payment_method_id:int, title:string}>
     */
    public function list(DateRange $range): array
    {
        $visible = $this->visibleMethodIds($range);
        if ($visible === []) {
            return [];
        }

        $api = $this->poster->client();
        $methods = [];
        foreach (self::PAYMENT_TYPES as $type) {
            $rows = $api->request('settings.getPaymentMethods', [
                'money_type' => self::MONEY_TYPE,
                'payment_type' => $type,
            ], 'GET');
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new \UnexpectedValueException('Poster did not return a payment method list.');
            }
            foreach ($rows as $row) {
                if (!is_array($row) || self::paymentType($row) !== $type) {
                    continue;
                }
                $id = self::positiveInt($row['payment_method_id'] ?? null);
                if ($id === null || !isset($visible[$id])) {
                    continue;
                }
                $method = self::project($row, $id);
                if (isset($methods[$id]) && $methods[$id] !== $method) {
                    throw new \UnexpectedValueException('Poster returned conflicting payment method entries.');
                }
                $methods[$id] = $method;
            }
        }

        ksort($methods, SORT_NUMERIC);
        return array_values($methods);
    }

    /**
     * @return array{payment_method_id:int, title:string}|null
     */
    public function detail(DateRange $range, int $methodId): ?array
    {
        if ($methodId < 1) {
            throw new \InvalidArgumentException('Payment method ID must be a positive integer.');
        }
        if (!isset($this->visibleMethodIds($range)[$methodId])) {
            return null;
        }

        $row = $this->poster->client()->request('settings.getPaymentMethod', [
            'payment_method_id' => $methodId,
        ], 'GET');
        if ($row === null || $row === [] || $row === ['response' => null]) {
            return null;
        }
        if (!is_array($row) || self::positiveInt($row['payment_method_id'] ?? null) !== $methodId) {
            throw new \UnexpectedValueException('Poster did not return the requested payment method ID.');
        }
        return self::paymentType($row) === null ? null : self::project($row, $methodId);
    }

    /**
     * @return array<int, true>
     */
    private function visibleMethodIds(DateRange $range): array
    {
        $ids = [];
        foreach ($this->checks->listClosedInRange($range) as $check) {
            if ($check->posterPaymentMethodId > 0) {
                $ids[$check->posterPaymentMethodId] = true;
            }
        }
        return $ids;
    }

    /** @param array<array-key, mixed> $row */
    private static function paymentType(array $row): ?int
    {
        $type = self::positiveInt($row['payment_type'] ?? null);
        if (self::positiveInt($row['money_type'] ?? null) !== self::MONEY_TYPE
            || !in_array($type, self::PAYMENT_TYPES, true)) {
            return null;
        }
        return $type;
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array{payment_method_id:int, title:string}
     */
    private static function project(array $row, int $id): array
    {
        $title = $row['title'] ?? null;
        if (!is_string($title) || trim($title) === '') {
            throw new \UnexpectedValueException('Poster payment method has no valid title.');
        }
        return ['payment_method_id' => $id, 'title' => trim($title)];
    }
}
