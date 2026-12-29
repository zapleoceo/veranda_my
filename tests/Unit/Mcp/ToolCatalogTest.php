<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Domain\Caller;
use App\Mcp\Http\TokenPageController;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\StopListTools;
use App\Services\UserPermissionsService;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require_once __DIR__ . '/Fakes.php';

/** Каталог из боевого контейнера: какие права что открывают. */
final class ToolCatalogTest extends TestCase
{
    protected function tearDown(): void { $_SESSION = []; }

    private static function registry(): ToolRegistry
    {
        return (new ContainerBuilder())->addDefinitions(require dirname(__DIR__, 3) . '/src/Bootstrap/container.php')
            ->build()->get(ToolRegistry::class);
    }

    /** @return list<string> */
    private static function names(array $rights): array
    {
        $caller = new Caller('x@example.com', 1, UserPermissionsService::effective((string) json_encode(array_fill_keys($rights, 1))), true);
        return array_map(static fn ($t) => $t->name, self::registry()->availableTo($caller));
    }

    public static function sections(): array
    {
        return [
            'нет прав'   => [[], []],
            'payday'     => [['payday'], [
                'payday_day', 'payday_expenses', 'payday_balances', 'payday_transfers', 'payday_cash_shifts',
                'payday_supplies', 'payday_supply', 'payday_supply_items', 'payday_supply_catalog',
                'payday_storage', 'payday_ingredient', 'payday_pack',
                'payday_cash_shift', 'payday_cash_shift_transaction', 'payday_checks',
                'payday_payment_methods', 'payday_payment_method', 'payday_finance_lookup', 'payday_employees',
                'payday_finance_transactions', 'payday_finance_transaction',
            ]],
            'cashflow'   => [['cashflow'], ['cashflow_month', 'cashflow_day_revenue', 'cashflow_day_checks', 'cashflow_day_column']],
            'roma'       => [['roma'], ['roma_product_sales']],
            'banya'      => [['banya'], ['banya_month_report', 'banya_day_report', 'banya_checks', 'banya_tables_list', 'banya_table_report']],
            'zapara'     => [['zapara'], ['zapara_day', 'zapara_range']],
            'neworder'   => [['neworder'], ['order_menu', 'order_locations', 'order_open_checks', 'order_guest_open_checks', 'order_pickup_create', 'order_pickup_status', 'order_guest_lookup', 'order_staff_create', 'order_staff_append', 'order_staff_status']],
            'stoplist'   => [['stoplist'], ['stoplist_active', 'stoplist_history']],
            'schedule'   => [['schedule'], ['schedule_current', 'schedule_staff', 'schedule_versions']],
            'bloggers'   => [['bloggers'], ['bloggers_report']],
            'кухня'      => [['kitchen_online'], ['kitchen_now']],
            'таблица'    => [['rawdata'], ['kitchen_receipts']],
            'брони'      => [['reservations'], ['reservations_list', 'reservation_get']],
            'только vposter' => [['vposter_button'], []],
            'брони и vposter' => [['reservations', 'vposter_button'], ['reservations_list', 'reservation_get', 'reservation_halls', 'reservation_tables']],
            'сотрудники' => [['employees'], ['employees_worked_hours']],
        ];
    }

    #[DataProvider('sections')]
    public function test_each_right_opens_only_its_section(array $rights, array $tools): void
    {
        self::assertSame($tools, self::names($rights));
    }

    public function test_read_only_token_cannot_order(): void
    {
        $registry = self::registry();
        $caller = new Caller('x@example.com', 1, ['neworder' => true]);
        self::assertNull($registry->find('order_pickup_create', $caller));
        self::assertNull($registry->find('order_staff_create', $caller));
        self::assertNull($registry->find('order_staff_append', $caller));
        self::assertNotNull($registry->find('order_staff_status', $caller));
        self::assertNotNull($registry->find('order_pickup_status', $caller));
        self::assertNotNull($registry->find('order_pickup_create', new Caller('x@example.com', 1, ['neworder' => true], true)));
        self::assertNull($registry->find('order_pickup_create', new Caller('x@example.com', 1, ['schedule' => true], true)));
    }

    public function test_admin_does_not_get_payday_as_on_the_site(): void
    {
        $names = self::names(['admin']);
        self::assertContains('cashflow_month', $names);
        self::assertContains('roma_product_sales', $names);
        self::assertContains('banya_month_report', $names);
        self::assertContains('banya_day_report', $names);
        self::assertContains('banya_tables_list', $names);
        self::assertContains('banya_table_report', $names);
        self::assertContains('employees_worked_hours', $names);
        self::assertContains('stoplist_active', $names);
        self::assertNotContains('payday_day', $names);
        self::assertContains('reservation_halls', $names);
        self::assertContains('reservation_tables', $names);
        self::assertContains('menu_admin_items', $names);
        self::assertContains('banya_checks', $names);
        self::assertContains('menu_admin_product', $names);
        self::assertContains('menu_admin_workshops', $names);
        self::assertContains('menu_admin_categories', $names);
        self::assertContains('menu_admin_ingredient_categories', $names);
        self::assertContains('menu_admin_ingredient_category', $names);
        self::assertContains('menu_admin_prepacks', $names);
    }

    public function test_stop_list_rights_are_the_same_as_in_the_mini_app(): void
    {
        foreach (array_keys(UserPermissionsService::effective(null)) as $key) {
            $row = ['telegram_username' => 'x', 'permissions_json' => json_encode([$key => 1])];
            self::assertSame(\App\Delivery\Services\DishStopService::allowed($row), in_array($key, StopListTools::PERMISSIONS, true), $key);
        }
    }

    public function test_personal_data_is_not_given_until_the_owner_decides(): void
    {
        $service = new class {
            public function getReservationsList(string $from, string $to, bool $deleted): array
            {
                return $deleted ? throw new \LogicException('удалённые брони не читаем') : [[
                    'id' => 7, 'guests' => 4, 'name' => 'Гость', 'phone' => '+84', 'whatsapp_phone' => '+84',
                    'tg_username' => 'g', 'comment' => 'позвоните', 'preorder_text' => 'Гость', 'qr_url' => 'q',
                ]];
            }
            public function fetchEmployees(): array { return [['id' => 1, 'name' => 'Имя', 'rate_per_hour' => 30000, 'rate' => 1]]; }
            public function fetchHalls(): array { return []; }
            public function listZones(): array { return []; }
            public function report(): array { return ['rows' => [['promocode' => 'A', 'email' => 'b@example.com', 'paid' => 500]], 'totals' => []]; }
        };
        $caller = new Caller('x@example.com', 1, []);
        $give = static function (\App\Mcp\Tools\AbstractToolset $set, string $name) use ($caller): array {
            foreach ($set->tools() as $t) if ($t->name === $name) return ($t->handler)(new \App\Mcp\Domain\Args([]), $caller);
            self::fail($name);
        };
        $all = static fn (): object => $service;
        self::assertSame([['id' => 7, 'guests' => 4]], $give(new \App\Mcp\Tools\ReservationTools($all), 'reservations_list')['reservations']);
        self::assertSame([['id' => 1, 'name' => 'Имя']], $give(new \App\Mcp\Tools\ScheduleTools($all), 'schedule_staff')['employees']);
        self::assertSame([['promocode' => 'A', 'paid' => 5]], $give(new \App\Mcp\Tools\BloggerTools($all), 'bloggers_report')['rows']);
    }

    public function test_every_description_is_valid_for_clients(): void
    {
        $all = new Caller('x@example.com', 1, array_fill_keys(array_keys(UserPermissionsService::effective(null)), true), true);
        $tools = self::registry()->availableTo($all);
        self::assertCount(63, $tools);
        foreach ($tools as $tool) {
            $d = json_decode((string) json_encode($tool->describe()));
            self::assertMatchesRegularExpression('/\A[a-z_]{1,64}\z/', $d->name);
            self::assertInstanceOf(\stdClass::class, $d->inputSchema->properties, $d->name);
            self::assertSame(!in_array($d->name, ['order_pickup_create', 'order_staff_create', 'order_staff_append'], true), $d->annotations->readOnlyHint);
        }
    }

    public function test_token_page_shows_own_tokens_and_only_admin_sees_all(): void
    {
        $tokens = new FakeTokens();
        $tokens->issue('staff@example.com', 'мой ноутбук');
        $tokens->issue('boss@example.com', 'чужой телефон');
        $page = new TokenPageController($tokens, self::registry(), 'https://veranda.my');
        $open = static function (array $body = []) use ($page): string {
            $r = (new ServerRequestFactory())->createServerRequest($body ? 'POST' : 'GET', '/admin/mcp')
                ->withAttribute('user_email', 'staff@example.com')->withParsedBody($body);
            return (string) $page->index($r, new Response())->getBody();
        };

        $_SESSION = ['user_email' => 'staff@example.com', 'user_permissions' => ['schedule' => true]];
        $html = $open();
        self::assertStringContainsString('мой ноутбук', $html);
        self::assertStringNotContainsString('чужой телефон', $html);
        self::assertStringContainsString('График смен', $html);
        self::assertStringNotContainsString('Финотчёт за месяц', $html);

        $csrf = $_SESSION['mcp_tokens_csrf'];
        $open(['revoke' => '2', 'csrf' => $csrf]);
        self::assertCount(2, $tokens->rows, 'чужой токен сотрудник не отзовёт');
        $open(['create' => '1', 'csrf' => 'bad']);
        self::assertCount(2, $tokens->rows, 'без CSRF токен не создаётся');
        self::assertStringContainsString('vrnd_mcp_3', $open(['create' => '1', 'name' => 'новый', 'csrf' => $csrf]));
        self::assertStringNotContainsString('vrnd_mcp_3', $open(), 'второй раз токен не показывается');

        $_SESSION['user_permissions'] = ['admin' => true];
        self::assertStringContainsString('чужой телефон', $open());
        $open(['revoke' => '2', 'csrf' => $csrf]);
        self::assertCount(2, $tokens->rows, 'администратор отозвал чужой токен');
    }
}
