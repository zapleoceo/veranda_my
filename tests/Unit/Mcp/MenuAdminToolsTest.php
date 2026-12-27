<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Caller;
use App\Mcp\Domain\ToolError;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\MenuAdminTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;

final class MenuAdminToolsTest extends TestCase
{
    public function testAdminReadsOnlyCatalogFieldsUsingTheExactPosterMethods(): void
    {
        $active = ['workshop_id' => '4', 'workshop_name' => 'Горячий цех', 'delete' => '0'];
        $poster = new ScriptedPoster([
            'menu.getProduct' => [
                'product_id' => '17',
                'product_name' => 'Чай',
                'menu_category_id' => '2',
                'workshop' => '4',
                'cost' => '100',
                'ingredients' => ['6'],
            ],
            'menu.getWorkshop' => $active,
            'menu.getWorkshops' => [$active, ['workshop_id' => 5, 'workshop_name' => 'Архив', 'delete' => '1']],
        ]);
        $registry = new ToolRegistry([new MenuAdminTools(static fn () => $poster)]);
        $ordering = new Caller('ordering@example.com', 1, ['neworder' => true], true);
        $admin = new Caller('admin@example.com', 2, ['admin' => true]);

        self::assertNull($registry->find('menu_admin_product', $ordering));
        self::assertNull($registry->find('menu_admin_workshops', $ordering));
        $product = $registry->find('menu_admin_product', $admin);
        $workshops = $registry->find('menu_admin_workshops', $admin);
        self::assertNotNull($product);
        self::assertNotNull($workshops);
        self::assertSame(['product' => [
            'product_id' => 17, 'product_name' => 'Чай', 'category_id' => 2, 'workshop_id' => 4,
        ]], ($product->handler)(new Args(['product_id' => 17]), $admin));

        $expected = ['workshops' => [['workshop_id' => 4, 'workshop_name' => 'Горячий цех']]];
        self::assertSame($expected, ($workshops->handler)(new Args(['workshop_id' => 4]), $admin));
        self::assertSame($expected, ($workshops->handler)(new Args([]), $admin));
        self::assertSame([
            ['method' => 'menu.getProduct', 'params' => ['product_id' => 17], 'http' => 'GET'],
            ['method' => 'menu.getWorkshop', 'params' => ['workshop_id' => 4], 'http' => 'GET'],
            ['method' => 'menu.getWorkshops', 'params' => [], 'http' => 'GET'],
        ], $poster->calls);

        $this->expectException(\UnexpectedValueException::class);
        ($workshops->handler)(new Args(['workshop_id' => 5]), $admin);
    }

    #[DataProvider('emptyWorkshopIds')]
    public function testAnExplicitEmptyWorkshopIdMakesNoPosterRequest(mixed $id): void
    {
        $poster = new ScriptedPoster();
        $registry = new ToolRegistry([new MenuAdminTools(static fn () => $poster)]);
        $admin = new Caller('admin@example.com', 2, ['admin' => true]);
        $workshops = $registry->find('menu_admin_workshops', $admin);
        self::assertNotNull($workshops);

        try {
            ($workshops->handler)(new Args(['workshop_id' => $id]), $admin);
            self::fail('Передан пустой ID цеха.');
        } catch (ToolError) {
            self::assertSame([], $poster->calls);
        }
    }

    public static function emptyWorkshopIds(): array
    {
        return ['null' => [null], 'пустая строка' => ['']];
    }
}
