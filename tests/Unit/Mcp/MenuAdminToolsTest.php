<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Infrastructure\Database;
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

    public function testProductCategoriesUseTheCatalogRoleAndReturnOnlyVisibleNames(): void
    {
        $named = ['category_id' => '5', 'category_name' => 'Чай', 'category_hidden' => 0, 'fiscal' => 1];
        $poster = new ScriptedPoster([
            'menu.getCategory' => $named,
            'menu.getCategories' => [
                $named,
                ['category_id' => 6, 'category_name' => 'Архив', 'category_hidden' => '1'],
                ['category_id' => 7, 'category_name' => 'Старая категория', 'delete' => '1'],
            ],
        ]);
        $registry = new ToolRegistry([new MenuAdminTools(static fn () => $poster)]);
        $admin = new Caller('admin@example.com', 2, ['admin' => true]);
        $ordering = new Caller('ordering@example.com', 1, ['neworder' => true], true);
        self::assertNull($registry->find('menu_admin_categories', $ordering));
        $tool = $registry->find('menu_admin_categories', $admin);
        self::assertNotNull($tool);
        $expected = ['categories' => [['category_id' => 5, 'category_name' => 'Чай']]];
        self::assertSame($expected, ($tool->handler)(new Args(['category_id' => 5]), $admin));
        self::assertSame($expected, ($tool->handler)(new Args([]), $admin));
        self::assertSame([
            ['method' => 'menu.getCategory', 'params' => ['category_id' => 5], 'http' => 'GET'],
            ['method' => 'menu.getCategories', 'params' => [], 'http' => 'GET'],
        ], $poster->calls);

        $this->expectException(\UnexpectedValueException::class);
        ($tool->handler)(new Args(['category_id' => 8]), $admin);
    }

    public function testIngredientCategoryReadsOneIdAndReturnsOnlyItsIdentity(): void
    {
        $poster = new ScriptedPoster([
            'menu.getCategoryIngredients' => static fn (array $params) => match ($params['category_id']) {
                5 => ['category_id' => '5', 'name' => 'Чай', 'id_1c' => 'ignored'],
                6 => ['category_id' => '6', 'category_name' => 'Кофе'],
                7 => null,
                8 => ['category_id' => '9', 'category_name' => 'Другая запись'],
            },
        ]);
        $registry = new ToolRegistry([new MenuAdminTools(static fn () => $poster)]);
        $admin = new Caller('admin@example.com', 2, ['admin' => true]);
        $ordering = new Caller('ordering@example.com', 1, ['neworder' => true], true);
        self::assertNull($registry->find('menu_admin_ingredient_category', $ordering));
        $tool = $registry->find('menu_admin_ingredient_category', $admin);
        self::assertNotNull($tool);
        self::assertTrue($tool->readOnly);
        self::assertSame(['category_id'], $tool->required);

        self::assertSame(['category' => ['category_id' => 5, 'category_name' => 'Чай']],
            ($tool->handler)(new Args(['category_id' => 5]), $admin));
        self::assertSame(['category' => ['category_id' => 6, 'category_name' => 'Кофе']],
            ($tool->handler)(new Args(['category_id' => 6]), $admin));
        self::assertSame(['category' => null], ($tool->handler)(new Args(['category_id' => 7]), $admin));
        self::assertSame([
            ['method' => 'menu.getCategoryIngredients', 'params' => ['category_id' => 5], 'http' => 'GET'],
            ['method' => 'menu.getCategoryIngredients', 'params' => ['category_id' => 6], 'http' => 'GET'],
            ['method' => 'menu.getCategoryIngredients', 'params' => ['category_id' => 7], 'http' => 'GET'],
        ], $poster->calls);

        $this->expectException(\UnexpectedValueException::class);
        ($tool->handler)(new Args(['category_id' => 8]), $admin);
    }

    public function testIngredientCategoriesReadOnlyListSharesAdminRoleAndSafeIdentity(): void
    {
        $poster = new ScriptedPoster([
            'menu.getCategoriesIngredients' => [
                ['category_id' => '5', 'name' => 'Meat', 'id_1c' => 'private'],
                ['category_id' => 6, 'category_name' => 'Vegetables', 'extra' => 'ignored'],
            ],
        ]);
        $registry = new ToolRegistry([new MenuAdminTools(static fn () => $poster)]);
        $admin = new Caller('admin@example.com', 2, ['admin' => true]);
        foreach (['neworder', 'payday', 'employees'] as $right) {
            self::assertNull($registry->find('menu_admin_ingredient_categories',
                new Caller('staff@example.com', 3, [$right => true], true)));
        }
        $tool = $registry->find('menu_admin_ingredient_categories', $admin);
        self::assertNotNull($tool);
        self::assertTrue($tool->readOnly);
        self::assertSame([], $tool->required);
        self::assertSame(['categories' => [
            ['category_id' => 5, 'category_name' => 'Meat'],
            ['category_id' => 6, 'category_name' => 'Vegetables'],
        ]], ($tool->handler)(new Args([]), $admin));
        self::assertSame([['method' => 'menu.getCategoriesIngredients', 'params' => [], 'http' => 'GET']], $poster->calls);
    }

    public function testIngredientCategoriesRejectMalformedOrDuplicateRows(): void
    {
        $admin = new Caller('admin@example.com', 2, ['admin' => true]);
        foreach ([
            null,
            ['category_id' => 1, 'name' => 'not a list'],
            [['category_id' => true, 'name' => 'invalid']],
            [['category_id' => 2, 'name' => 'first'], ['category_id' => 2, 'name' => 'duplicate']],
        ] as $response) {
            $poster = new ScriptedPoster(['menu.getCategoriesIngredients' => $response]);
            $tool = (new ToolRegistry([new MenuAdminTools(static fn () => $poster)]))
                ->find('menu_admin_ingredient_categories', $admin);
            try {
                ($tool->handler)(new Args([]), $admin);
                self::fail('Malformed category list must not be returned as valid data.');
            } catch (\UnexpectedValueException) {
                self::assertSame([['method' => 'menu.getCategoriesIngredients', 'params' => [], 'http' => 'GET']], $poster->calls);
            }
        }
    }

    public function testPrepackDetailRejectsADifferentPosterProduct(): void
    {
        $poster = new ScriptedPoster(['menu.getPrepack' => ['product_id' => 18, 'product_name' => 'Тесто']]);
        $rows = $this->createMock(\PDOStatement::class);
        $rows->method('fetchAll')->willReturn([['poster_id' => '17', 'name_raw' => 'Тесто', 'poster_type' => '1']]);
        $db = $this->createMock(Database::class);
        $db->method('t')->with('poster_menu_items')->willReturn('poster_menu_items');
        $db->expects(self::once())->method('query')->with(self::isType('string'), [17])->willReturn($rows);
        $registry = new ToolRegistry([new MenuAdminTools(static fn (string $id) => $id === Database::class ? $db : $poster)]);
        $admin = new Caller('admin@example.com', 2, ['admin' => true]);
        $tool = $registry->find('menu_admin_prepacks', $admin);
        self::assertNotNull($tool);

        $this->expectException(\UnexpectedValueException::class);
        ($tool->handler)(new Args(['product_id' => 17]), $admin);
    }

    #[DataProvider('emptyDirectoryIds')]
    public function testAnExplicitEmptyDirectoryIdMakesNoPosterRequest(string $name, string $argument, mixed $id): void
    {
        $poster = new ScriptedPoster();
        $registry = new ToolRegistry([new MenuAdminTools(static fn () => $poster)]);
        $admin = new Caller('admin@example.com', 2, ['admin' => true]);
        $tool = $registry->find($name, $admin);
        self::assertNotNull($tool);

        try {
            ($tool->handler)(new Args([$argument => $id]), $admin);
            self::fail('Передан пустой ID записи справочника.');
        } catch (ToolError) {
            self::assertSame([], $poster->calls);
        }
    }

    public static function emptyDirectoryIds(): array
    {
        return [
            'null workshop ID' => ['menu_admin_workshops', 'workshop_id', null],
            'empty workshop ID' => ['menu_admin_workshops', 'workshop_id', ''],
            'null category ID' => ['menu_admin_categories', 'category_id', null],
            'empty category ID' => ['menu_admin_categories', 'category_id', ''],
            'empty ingredient category ID' => ['menu_admin_ingredient_category', 'category_id', ''],
            'null prepack ID' => ['menu_admin_prepacks', 'product_id', null],
            'empty prepack ID' => ['menu_admin_prepacks', 'product_id', ''],
            'zero prepack ID' => ['menu_admin_prepacks', 'product_id', 0],
        ];
    }
}
