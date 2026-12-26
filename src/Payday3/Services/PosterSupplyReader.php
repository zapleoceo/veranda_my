<?php

declare(strict_types=1);

namespace App\Payday3\Services;

use App\Payday3\Contracts\PosterApiProviderInterface;

final class PosterSupplyReader
{
    public function __construct(private readonly PosterApiProviderInterface $poster) {}

    /** @return array<string, mixed> */
    public function detail(int $supplyId): array
    {
        $row = $this->read('storage.getSupply', $supplyId);
        if ($row === null || $row === [] || $row === ['response' => null]) {
            throw new \DomainException('Поставка не найдена.');
        }
        if (!is_array($row) || self::integer($row['supply_id'] ?? null) !== $supplyId) {
            throw new \UnexpectedValueException('Malformed Poster supply response.');
        }

        return [
            'supply_id' => $supplyId,
            'storage_id' => self::optionalId($row['storage_id'] ?? null),
            'supplier_id' => self::optionalId($row['supplier_id'] ?? null),
            'account_id' => self::optionalId($row['account_id'] ?? null),
            'date' => self::text($row['date'] ?? null, 32),
            'in_inventory' => self::flag($row['in_inventory'] ?? null),
            'ingredients' => self::lines($row['ingredients'] ?? null, includeMoney: false),
        ];
    }

    /** @return array{supply_id: int, ingredients: list<array<string, mixed>>} */
    public function ingredients(int $supplyId): array
    {
        return [
            'supply_id' => $supplyId,
            'ingredients' => self::lines($this->read('storage.getSupplyIngredients', $supplyId), includeMoney: true),
        ];
    }

    private function read(string $method, int $supplyId): mixed
    {
        if ($supplyId <= 0) {
            throw new \InvalidArgumentException('Supply ID must be a positive integer.');
        }

        try {
            return $this->poster->client()->request($method, ['supply_id' => $supplyId], 'GET');
        } catch (\Exception $error) {
            // PosterAPI currently reports HTTP status only in its exception text.
            if (str_starts_with($error->getMessage(), "Poster API Error: http=404 method={$method} ")) {
                throw new \DomainException('Поставка не найдена.');
            }
            throw new \RuntimeException('Poster supply read failed.');
        }
    }

    /** @return list<array<string, mixed>> */
    private static function lines(mixed $rows, bool $includeMoney): array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \UnexpectedValueException('Malformed Poster supply ingredients.');
        }

        $ingredients = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \UnexpectedValueException('Malformed Poster supply ingredient.');
            }
            $quantity = $row['supply_ingredient_num'] ?? null;
            $unit = $row['ingredient_unit'] ?? null;
            if ((!is_int($quantity) && !is_float($quantity) && !is_string($quantity))
                || !preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', (string) $quantity)
                || !in_array($unit, ['kg', 'p', 'l'], true)) {
                throw new \UnexpectedValueException('Malformed Poster supply ingredient quantity or unit.');
            }

            $ingredient = [
                'ingredient_id' => self::integer($row['ingredient_id'] ?? null),
                'ingredient_name' => self::text($row['ingredient_name'] ?? null, 255),
                'quantity' => (string) $quantity,
                'unit' => $unit,
            ];
            if ($includeMoney) {
                // Only getSupplyIngredients documents both line amounts in minor units.
                $ingredient['amount_minor'] = self::integer($row['supply_ingredient_sum'] ?? null, allowNegative: true);
                $netto = $row['supply_ingredient_sum_netto'] ?? null;
                $ingredient['amount_excl_vat_minor'] = $netto === null ? null : self::integer($netto, allowNegative: true);
            } else {
                $ingredient['product_id'] = self::optionalId($row['product_id'] ?? null);
                $ingredient['pack_id'] = self::optionalId($row['pack_id'] ?? null);
                $ingredient['deleted'] = self::flag($row['ing_delete'] ?? null);
            }
            $ingredients[] = $ingredient;
        }
        return $ingredients;
    }

    private static function integer(mixed $value, bool $allowNegative = false): int
    {
        if (is_int($value) && ($allowNegative || $value >= 0)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A-?(?:0|[1-9][0-9]*)\z/', $value)) {
            $number = filter_var($value, FILTER_VALIDATE_INT);
            if ($number !== false && ($allowNegative || $number >= 0)) {
                return $number;
            }
        }
        throw new \UnexpectedValueException('Malformed numeric value in Poster supply response.');
    }

    private static function optionalId(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : self::integer($value);
    }

    private static function flag(mixed $value): ?bool
    {
        return match ($value) {
            null => null,
            0, '0' => false,
            1, '1' => true,
            default => throw new \UnexpectedValueException('Malformed flag in Poster supply response.'),
        };
    }

    private static function text(mixed $value, int $maxLength): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || mb_strlen($value) > $maxLength) {
            throw new \UnexpectedValueException('Malformed text in Poster supply response.');
        }
        return $value;
    }
}
