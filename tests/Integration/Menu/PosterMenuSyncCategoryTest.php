<?php

declare(strict_types=1);

namespace Tests\Integration\Menu;

use App\Classes\Database;
use App\Classes\PosterAPI;
use App\Classes\PosterMenuSync;
use PHPUnit\Framework\TestCase;

/**
 * Настоящая MariaDB (job «MCP на MariaDB» в ci.yml). Свои таблицы с суффиксом,
 * поэтому соседним тестам базы не мешает.
 */
final class PosterMenuSyncCategoryTest extends TestCase
{
    private const SUFFIX = 'menucat';
    private const COCKTAILS = 24;
    private const MOCKTAILS = 23;

    private Database $db;

    protected function setUp(): void
    {
        if (getenv('MCP_TEST_DB') !== '1') self::markTestSkipped('Нужна тестовая MariaDB.');
        if (($_ENV['DB_HOST'] ?? '') !== '127.0.0.1' || ($_ENV['DB_NAME'] ?? '') !== 'mcp_test') {
            throw new \RuntimeException('Это не одноразовая база из ci.yml.');
        }
        $this->db = new Database('127.0.0.1', 'mcp_test', (string) $_ENV['DB_USER'], (string) $_ENV['DB_PASS'], self::SUFFIX);
        $this->dropTables();
        $this->db->createMenuTables();
        $this->db->query("CREATE TABLE {$this->db->t('system_meta')} (
            meta_key VARCHAR(64) NOT NULL PRIMARY KEY, meta_value TEXT,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->dropTables();
    }

    public function test_item_follows_category_change_made_in_poster(): void
    {
        $this->sync(self::COCKTAILS);
        self::assertSame(self::COCKTAILS, $this->siteCategory());

        $this->sync(self::MOCKTAILS);
        self::assertSame(self::MOCKTAILS, $this->siteCategory());
    }

    public function test_admin_choice_holds_until_poster_changes(): void
    {
        $this->sync(self::COCKTAILS);
        $this->moveOnSite(self::MOCKTAILS);

        $this->sync(self::COCKTAILS);
        self::assertSame(self::MOCKTAILS, $this->siteCategory());
    }

    public function test_custom_site_category_is_never_replaced(): void
    {
        $this->sync(self::COCKTAILS);
        $mc = $this->db->t('menu_categories');
        $this->db->query("INSERT INTO {$mc} (poster_id, workshop_id, name_raw) SELECT 900001, workshop_id, 'Своя' FROM {$mc} LIMIT 1");
        $this->moveOnSite(900001);

        $this->sync(self::MOCKTAILS);
        self::assertSame(900001, $this->siteCategory());
    }

    public function test_items_stuck_before_the_fix_are_realigned_once(): void
    {
        $this->sync(self::MOCKTAILS);
        $meta = $this->db->t('system_meta');
        $this->moveOnSite(self::COCKTAILS);
        $this->db->query("DELETE FROM {$meta} WHERE meta_key = 'menu_category_realign_v1'");

        $this->sync(self::MOCKTAILS);
        self::assertSame(self::MOCKTAILS, $this->siteCategory());

        $this->moveOnSite(self::COCKTAILS);
        $this->sync(self::MOCKTAILS);
        self::assertSame(self::COCKTAILS, $this->siteCategory());
    }

    private function sync(int $posterCategory): void
    {
        $api = new class ($posterCategory) extends PosterAPI {
            public function __construct(private int $category) {}

            public function request(string $method, array $params = [], string $httpMethod = 'GET', bool $isV3 = false)
            {
                return match ($method) {
                    'menu.getProducts' => [['product_id' => 498, 'product_name' => 'Манго чили', 'menu_category_id' => $this->category]],
                    'menu.getCategories' => [
                        ['category_id' => 33, 'category_name' => 'Бар'],
                        ['category_id' => 23, 'category_name' => 'Моктейли', 'parent_category' => 33],
                        ['category_id' => 24, 'category_name' => 'Коктейли', 'parent_category' => 33],
                    ],
                    default => [],
                };
            }
        };
        (new PosterMenuSync($api, $this->db))->sync();
    }

    private function siteCategory(): int
    {
        return (int) $this->db->query(
            "SELECT c.poster_id FROM {$this->db->t('menu_items')} i
             JOIN {$this->db->t('menu_categories')} c ON c.id = i.category_id"
        )->fetchColumn();
    }

    private function moveOnSite(int $posterCategory): void
    {
        $this->db->query(
            "UPDATE {$this->db->t('menu_items')} SET category_id =
             (SELECT id FROM {$this->db->t('menu_categories')} WHERE poster_id = ?)",
            [$posterCategory]
        );
    }

    private function dropTables(): void
    {
        foreach (['menu_item_tr', 'menu_items', 'menu_category_tr', 'menu_categories', 'menu_workshop_tr', 'menu_workshops', 'poster_menu_items', 'system_meta'] as $table) {
            $this->db->query("DROP TABLE IF EXISTS {$this->db->t($table)}");
        }
    }
}
