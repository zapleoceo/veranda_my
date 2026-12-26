<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Payday3\Services\PosterSupplyReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;

final class PosterSupplyReaderTest extends TestCase
{
    public function testDetailKeepsDocumentedIdentityAndQuantityWithoutGuessingTheAmounts(): void
    {
        $poster = new ScriptedPoster(['storage.getSupply' => [
            'supply_id' => '46', 'storage_id' => '2', 'supplier_id' => '4', 'account_id' => '',
            'in_inventory' => '1', 'date' => '2026-12-26 09:00:00', 'supply_sum' => '1818000.00',
            'discount' => 123000, 'credit' => 597000, 'payout' => 1098000, 'supply_comment' => 'private note',
            'ingredients' => [[
                'ingredient_id' => '66', 'product_id' => '86', 'ingredient_name' => 'Example cups',
                'supply_ingredient_num' => '324.0000000', 'ingredient_unit' => 'p', 'pack_id' => '3',
                'ing_delete' => '0', 'pack_count' => 13, 'supply_ingredient_sum' => '1695000.00',
            ]],
        ]]);

        self::assertSame([
            'supply_id' => 46, 'storage_id' => 2, 'supplier_id' => 4, 'account_id' => null,
            'date' => '2026-12-26 09:00:00', 'in_inventory' => true,
            'ingredients' => [[
                'ingredient_id' => 66, 'ingredient_name' => 'Example cups', 'quantity' => '324.0000000',
                'unit' => 'p', 'product_id' => 86, 'pack_id' => 3, 'deleted' => false,
            ]],
        ], (new PosterSupplyReader($poster))->detail(46));
        self::assertSame([['method' => 'storage.getSupply', 'params' => ['supply_id' => 46], 'http' => 'GET']], $poster->calls);
    }

    public function testIngredientReadKeepsMinorUnitsAndOptionalVatExclusiveAmount(): void
    {
        $poster = new ScriptedPoster(['storage.getSupplyIngredients' => [
            ['ingredient_id' => '66', 'ingredient_name' => 'Example cups', 'supply_ingredient_num' => '324.00000',
                'ingredient_unit' => 'p', 'supply_ingredient_sum' => '181800000', 'discount' => 123000],
            ['ingredient_id' => '68', 'ingredient_name' => 'Example flour', 'supply_ingredient_num' => '2.50000',
                'ingredient_unit' => 'kg', 'supply_ingredient_sum' => '15000', 'supply_ingredient_sum_netto' => '12500'],
        ]]);

        self::assertSame(['supply_id' => 46, 'ingredients' => [
            ['ingredient_id' => 66, 'ingredient_name' => 'Example cups', 'quantity' => '324.00000', 'unit' => 'p',
                'amount_minor' => 181800000, 'amount_excl_vat_minor' => null],
            ['ingredient_id' => 68, 'ingredient_name' => 'Example flour', 'quantity' => '2.50000', 'unit' => 'kg',
                'amount_minor' => 15000, 'amount_excl_vat_minor' => 12500],
        ]], (new PosterSupplyReader($poster))->ingredients(46));
        self::assertSame([[
            'method' => 'storage.getSupplyIngredients', 'params' => ['supply_id' => 46], 'http' => 'GET',
        ]], $poster->calls);
    }

    public function testEmptySupplyIngredientsIsAValidList(): void
    {
        $reader = new PosterSupplyReader(new ScriptedPoster(['storage.getSupplyIngredients' => []]));
        self::assertSame(['supply_id' => 46, 'ingredients' => []], $reader->ingredients(46));
    }

    public function testRejectsNonPositiveIdsBeforeCallingPoster(): void
    {
        $poster = new ScriptedPoster();
        $reader = new PosterSupplyReader($poster);
        foreach (['detail', 'ingredients'] as $operation) {
            foreach ([0, -1] as $id) {
                try {
                    $reader->$operation($id);
                    self::fail('Expected rejection of a non-positive supply ID.');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame('Supply ID must be a positive integer.', $error->getMessage());
                }
            }
        }
        self::assertSame([], $poster->calls);
    }

    #[DataProvider('invalidResponses')]
    public function testDistinguishesMissingSupplyMalformedResponsesAndUpstreamFailures(
        string $operation,
        string $method,
        mixed $response,
        string $exception,
        string $message,
    ): void {
        $reader = new PosterSupplyReader(new ScriptedPoster([$method => $response]));
        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        $reader->$operation(46);
    }

    /** @return iterable<string, array{string, string, mixed, class-string<\Throwable>, string}> */
    public static function invalidResponses(): iterable
    {
        yield 'empty detail' => ['detail', 'storage.getSupply', [], \DomainException::class, 'Поставка не найдена.'];
        yield 'null response envelope' => ['detail', 'storage.getSupply', ['response' => null], \DomainException::class,
            'Поставка не найдена.'];
        yield 'upstream not found' => ['ingredients', 'storage.getSupplyIngredients', static function (): never {
            throw new \Exception('Poster API Error: http=404 method=storage.getSupplyIngredients params={} body=opaque');
        }, \DomainException::class, 'Поставка не найдена.'];
        yield 'wrong supply ID' => ['detail', 'storage.getSupply', ['supply_id' => '47', 'ingredients' => []],
            \UnexpectedValueException::class, 'Malformed Poster supply response.'];
        yield 'detail missing ingredients' => ['detail', 'storage.getSupply', ['supply_id' => '46'],
            \UnexpectedValueException::class, 'Malformed Poster supply ingredients.'];
        yield 'ingredients is an object' => ['ingredients', 'storage.getSupplyIngredients', ['ingredients' => []],
            \UnexpectedValueException::class, 'Malformed Poster supply ingredients.'];
        yield 'line money is malformed' => ['ingredients', 'storage.getSupplyIngredients', [[
            'ingredient_id' => '66', 'supply_ingredient_num' => '3', 'ingredient_unit' => 'p',
            'supply_ingredient_sum' => '150.01',
        ]], \UnexpectedValueException::class, 'Malformed numeric value in Poster supply response.'];
        yield 'generic upstream failure' => ['detail', 'storage.getSupply', static function (): never {
            throw new \Exception('Poster API Error: http=503 method=storage.getSupply params={} body=opaque');
        }, \RuntimeException::class, 'Poster supply read failed.'];
    }
}
