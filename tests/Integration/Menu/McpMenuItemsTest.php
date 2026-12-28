<?php

declare(strict_types=1);

namespace Tests\Integration\Menu;

use App\Classes\Database as SchemaDatabase;
use App\Infrastructure\Database;
use App\Mcp\Domain\Args;
use App\Mcp\Domain\Caller;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\MenuAdminTools;
use PHPUnit\Framework\TestCase;

/** Список позиций меню на настоящей MariaDB: отбор, поиск, переводы, страницы. */
final class McpMenuItemsTest extends TestCase
{
    private const SUFFIX = 'mcpitems';

    private SchemaDatabase $schema;
    private \PDO $pdo;

    protected function setUp(): void
    {
        if (getenv('MCP_TEST_DB') !== '1') self::markTestSkipped('Нужна тестовая MariaDB.');
        if (($_ENV['DB_HOST'] ?? '') !== '127.0.0.1' || ($_ENV['DB_NAME'] ?? '') !== 'mcp_test') {
            throw new \RuntimeException('Это не одноразовая база из ci.yml.');
        }
        $this->schema = new SchemaDatabase('127.0.0.1', 'mcp_test', (string) $_ENV['DB_USER'], (string) $_ENV['DB_PASS'], self::SUFFIX);
        $this->dropTables();
        $this->schema->createMenuTables();
        $this->pdo = new \PDO('mysql:host=127.0.0.1;dbname=mcp_test;charset=utf8mb4', (string) $_ENV['DB_USER'], (string) $_ENV['DB_PASS'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->seed();
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) $this->dropTables();
    }

    public function test_lists_active_items_with_publication_status_and_translations(): void
    {
        $all = $this->items([]);
        self::assertSame(2, $all['total']);
        self::assertSame(1, $all['pages']);
        self::assertSame([17, 18], array_column($all['items'], 'product_id'));
        [$tea, $soup] = $all['items'];
        self::assertTrue($tea['published']);
        self::assertSame(45000, $tea['price_vnd']);
        self::assertSame(['title' => 'Jasmine tea', 'description' => 'Hot'], $tea['translations']->en);
        self::assertArrayNotHasKey('cost_raw', $tea);
        self::assertFalse($soup['published']);
        self::assertSame([], (array) $soup['translations']);
    }

    public function test_status_search_and_page(): void
    {
        self::assertSame([17], array_column($this->items(['status' => 'published'])['items'], 'product_id'));
        self::assertSame([18], array_column($this->items(['status' => 'unpublished'])['items'], 'product_id'));
        self::assertSame([17], array_column($this->items(['search' => 'Jasmine'])['items'], 'product_id'));
        self::assertSame([18], array_column($this->items(['search' => '18'])['items'], 'product_id'));
        self::assertSame(0, $this->items(['search' => '%'])['total']);
        self::assertSame([], $this->items(['page' => 2])['items']);
    }

    private function items(array $args): array
    {
        $db = (new \ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($db, $this->pdo);
        (new \ReflectionProperty(Database::class, 'tableSuffix'))->setValue($db, self::SUFFIX);

        $admin = new Caller('admin@example.com', 1, ['admin' => true]);
        $tool = (new ToolRegistry([new MenuAdminTools(static fn () => $db)]))->find('menu_admin_items', $admin);
        self::assertNotNull($tool);
        return ($tool->handler)(new Args($args), $admin);
    }

    private function seed(): void
    {
        $pmi = 'poster_menu_items' . self::SUFFIX;
        $mi = 'menu_items' . self::SUFFIX;
        $tr = 'menu_item_tr' . self::SUFFIX;
        $this->pdo->exec("INSERT INTO {$pmi} (id, poster_id, name_raw, price_raw, cost_raw, is_active) VALUES
            (1, 17, 'Чай', 45000, 10000, 1), (2, 18, 'Щи', 90000, 20000, 1), (3, 19, 'Убрано', 1000, 1, 0)");
        $this->pdo->exec("INSERT INTO {$mi} (id, poster_item_id, is_published) VALUES (1, 1, 1)");
        $this->pdo->exec("INSERT INTO {$tr} (item_id, lang, title, description) VALUES
            (1, 'en', 'Jasmine tea', 'Hot'), (1, 'ru', 'Жасминовый чай', NULL)");
    }

    private function dropTables(): void
    {
        foreach (['menu_item_tr', 'menu_items', 'menu_category_tr', 'menu_categories', 'menu_workshop_tr', 'menu_workshops', 'poster_menu_items'] as $table) {
            $this->schema->query('DROP TABLE IF EXISTS ' . $table . self::SUFFIX);
        }
    }
}
