<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Order\Domain\CartLine;
use App\Order\Services\CartPricer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Delivery\Support\Fakes;

require_once __DIR__ . '/Support/Fakes.php';

final class CartPricerTest extends TestCase
{
    private function line(array $r): CartLine { return CartLine::fromInput($r); }

    public function test_prices_from_the_menu_ignoring_anything_the_client_sends(): void
    {
        $cart = (new CartPricer())->price([
            $this->line(['product_id' => 301, 'count' => 2, 'price' => 1]),
            $this->line(['product_id' => 101, 'count' => 1, 'modifications' => [['id' => 55, 'count' => 1]]]),
            $this->line(['product_id' => 204, 'count' => 1, 'modificator_id' => 82]),
        ], CartPricer::catalog(Fakes::menu()));

        $this->assertSame([190000, 130000, 150000], array_map(fn($l) => $l->sumVnd, $cart->lines));
        $this->assertSame(470000, $cart->totalVnd());
        $this->assertSame('Шашлык +Сацебели', $cart->lines[1]->label);
        $this->assertSame('Бургер (Well)', $cart->lines[2]->label, 'the chosen variant replaces the base price');
    }

    public function test_a_dish_priced_only_by_its_variants_needs_one(): void
    {
        $this->expectExceptionMessage('unknown_modifier:0');
        (new CartPricer())->price([$this->line(['product_id' => 204, 'count' => 50])], CartPricer::catalog(Fakes::menu()));
    }

    public function test_discount_skips_no_discount_items(): void
    {
        $cart = (new CartPricer())->price([
            $this->line(['product_id' => 301, 'count' => 1]), // 95 000
            $this->line(['product_id' => 700, 'count' => 1]), // hookah 400 000, nodiscount
        ], CartPricer::catalog(Fakes::menu()));

        $this->assertSame(495000, $cart->totalVnd());
        $this->assertSame(95000, $cart->discountableVnd());
        $this->assertSame(47500, $cart->discountVnd(50));
        $this->assertSame(447500, $cart->totalAfterDiscountVnd(50));
        $this->assertSame(0, $cart->discountVnd(0));
        $this->assertSame(95000, $cart->discountVnd(250), 'a discount is capped at 100%');
    }

    public function test_rounding_of_fractional_counts_and_addons(): void
    {
        $cart = (new CartPricer())->price([
            $this->line(['product_id' => 101, 'count' => 1.5, 'modifications' => [['id' => 55, 'count' => 1.5]]]),
        ], CartPricer::catalog(Fakes::menu()));
        // unit = 120 000 + round(10 000 × 1.5) = 135 000; × 1.5 = 202 500
        $this->assertSame(202500, $cart->totalVnd());
        $this->assertSame(20250, $cart->discountVnd(10));
    }

    #[DataProvider('unknownProvider')]
    public function test_unknown_ids_are_rejected(array $row, string $code): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($code);
        (new CartPricer())->price([$this->line($row)], CartPricer::catalog(Fakes::menu()));
    }

    public static function unknownProvider(): array
    {
        return [
            'product'  => [['product_id' => 9999, 'count' => 1], 'unknown_product:9999'],
            'modifier' => [['product_id' => 204, 'count' => 1, 'modificator_id' => 1], 'unknown_modifier:1'],
            'addon'    => [['product_id' => 101, 'count' => 1, 'modifications' => [['id' => 777]]], 'unknown_addon:777'],
        ];
    }
}
