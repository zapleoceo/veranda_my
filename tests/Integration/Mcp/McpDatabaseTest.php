<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use App\Infrastructure\Database;
use App\Delivery\Domain\PlaceOrderRequest;
use App\Delivery\Infrastructure\InitDataValidator;
use App\Delivery\Infrastructure\OrderAppConfig;
use App\Delivery\Services\GuestAccountService;
use App\Delivery\Services\GuestMenuService;
use App\Delivery\Services\OrderPlacementService;
use App\Delivery\Services\StageNotifier;
use App\Mcp\Services\SelfOrderService;
use App\OnlineOrder\Contracts\GeocoderInterface;
use App\OnlineOrder\Contracts\DeliveryQuoteProviderInterface;
use App\OnlineOrder\Domain\DeliveryQuote;
use App\OnlineOrder\Domain\GeoPoint;
use App\OnlineOrder\Infrastructure\OnlineOrderConfig;
use App\OnlineOrder\Services\DeliveryQuoteService;
use App\Order\Services\CartPricer;
use Tests\Unit\Delivery\Support\Fakes;
use Tests\Unit\Delivery\Support\FakeDirectory;
use Tests\Unit\Delivery\Support\FakeLinks;
use Tests\Unit\Delivery\Support\FakeMenu;
use Tests\Unit\Delivery\Support\FakeStats;
use Tests\Unit\Delivery\Support\FakeWriter;
use Tests\Unit\Delivery\Support\FakeOrders;
use Tests\Unit\Delivery\Support\FakeNotifier;
use Tests\Unit\Delivery\Support\FakeFeed;
use App\Mcp\Contracts\ToolsetInterface;
use App\Mcp\Domain\Args;
use App\Mcp\Domain\Caller;
use App\Mcp\Domain\Tool;
use App\Mcp\Http\McpController;
use App\Mcp\Http\OAuthController;
use App\Mcp\Repositories\CallLogRepository;
use App\Mcp\Repositories\OAuthRepository;
use App\Mcp\Repositories\Schema;
use App\Mcp\Repositories\TokenRepository;
use App\Mcp\Services\McpServer;
use App\Mcp\Services\TokenAuthenticator;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\MenuAdminTools;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;

require_once dirname(__DIR__, 2) . '/Unit/Delivery/Support/Fakes.php';

/**
 * Настоящая MariaDB. Запускается только с MCP_TEST_DB=1 на пустой тестовой
 * базе (job «MCP на MariaDB» в ci.yml): таблицы здесь очищаются.
 */
final class McpDatabaseTest extends TestCase
{
    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private Database $db;
    private TokenRepository $tokens;
    private OAuthRepository $codes;

    protected function setUp(): void
    {
        if (getenv('MCP_TEST_DB') !== '1') self::markTestSkipped('Нужна тестовая MariaDB.');
        $_SESSION = [];
        $this->db = self::disposableDatabase();
        // Как на проде.
        $this->db->query("CREATE TABLE IF NOT EXISTS users (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, email VARCHAR(255) NOT NULL UNIQUE,
            permissions_json TEXT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
            name VARCHAR(100) NULL, telegram_username VARCHAR(100) NULL, telegram_user_id BIGINT NULL UNIQUE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        Schema::ensure($this->db);
        foreach (['users', 'mcp_tokens', 'mcp_calls', 'mcp_oauth_codes', 'mcp_order_requests', 'mcp_order_reservations', 'mcp_write_grants', 'mcp_guest_lookup_windows'] as $t) $this->db->query("DELETE FROM {$t}");
        $this->tokens = new TokenRepository($this->db);
        $this->codes  = new OAuthRepository($this->db);
        $this->addUser('staff@example.com', '{"schedule":1}');
    }

    /**
     * Дальше таблицы очищаются, поэтому базу создаёт и помечает сам тест. Базу
     * с таблицей users, но без метки, он не тронет, как бы она ни называлась.
     */
    private static function disposableDatabase(): Database
    {
        if (($_ENV['DB_HOST'] ?? '') !== '127.0.0.1' || ($_ENV['DB_NAME'] ?? '') !== 'mcp_test' || ($_ENV['DB_USER'] ?? '') !== 'mcp_ci') {
            throw new \RuntimeException('Это не одноразовая база из ci.yml.');
        }
        $db = Database::getInstance();
        $has = static fn (string $table): bool => $db->query(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]
        )->fetch() !== false;
        if (!$has('mcp_disposable_test_db')) {
            if ($has('users') || $has('mcp_tokens')) throw new \RuntimeException('В базе есть таблицы, созданные не этим тестом.');
            $db->query('CREATE TABLE mcp_disposable_test_db (id INT)');
        }
        return $db;
    }

    protected function tearDown(): void { $_SESSION = []; }

    public function test_admin_prepacks_use_only_active_menu_rows_with_a_confirmed_type(): void
    {
        $table = $this->db->t('poster_menu_items');
        $this->db->query("CREATE TEMPORARY TABLE {$table} (
            poster_id INT NOT NULL PRIMARY KEY, name_raw VARCHAR(255) NOT NULL, raw_json JSON, is_active TINYINT NOT NULL
        )");
        try {
            $this->assertAdminPrepacks($table);
        } finally {
            $this->db->query("DROP TEMPORARY TABLE {$table}");
        }
    }

    private function assertAdminPrepacks(string $table): void
    {
        $menu = [
            [17, 'Тесто', '{"type":1}', 1],
            [18, 'Соус', '{"type":"1"}', 1],
            [19, 'Архив', '{"type":1}', 0],
            [20, 'Блюдо', '{"type":2}', 1],
            [21, 'Неизвестный тип', '{}', 1],
            [22, 'Логический тип', '{"type":true}', 1],
            [23, 'Прежнее название', '{"type":1}', 1],
        ];
        foreach ($menu as $row) {
            $this->db->query("INSERT INTO {$table} (poster_id, name_raw, raw_json, is_active) VALUES (?, ?, ?, ?)", $row);
        }
        $dough = ['product_id' => '17', 'product_name' => 'Тесто', 'ingredients' => ['скрытый состав'], 'cost' => 100];
        $poster = new ScriptedPoster([
            'menu.getPrepack' => static fn (array $params) => $params['product_id'] === 23
                ? ['product_id' => 23, 'product_name' => 'Новое название'] : $dough,
            'menu.getPrepacks' => [
                $dough, ['product_id' => 18, 'product_name' => 'Соус'],
                ['product_id' => 19, 'product_name' => 'Архив'], ['product_id' => 20, 'product_name' => 'Блюдо'],
                ['product_id' => 21, 'product_name' => 'Неизвестный тип'],
                ['product_id' => 22, 'product_name' => 'Логический тип'],
                ['product_id' => 23, 'product_name' => 'Новое название'],
                ['product_id' => 24, 'product_name' => 'Вне меню'],
            ],
        ]);
        $registry = new ToolRegistry([new MenuAdminTools(fn (string $id) => $id === Database::class ? $this->db : $poster)]);
        $admin = new Caller('admin@example.com', 2, ['admin' => true]);
        $tool = $registry->find('menu_admin_prepacks', $admin);
        self::assertNotNull($tool);
        self::assertNull($registry->find('menu_admin_prepacks', new Caller('ordering@example.com', 1, ['neworder' => true])));
        self::assertNull($registry->find('menu_admin_prepacks', new Caller('payday@example.com', 3, ['payday' => true])));

        foreach ([19, 20, 21, 22, 24] as $outOfScope) {
            self::assertSame(['prepacks' => []], ($tool->handler)(new Args(['product_id' => $outOfScope]), $admin));
        }
        self::assertSame([], $poster->calls);
        self::assertSame(['prepacks' => []], ($tool->handler)(new Args(['product_id' => 23]), $admin));
        self::assertSame(['prepacks' => [['product_id' => 17, 'product_name' => 'Тесто']]],
            ($tool->handler)(new Args(['product_id' => 17]), $admin));
        self::assertSame(['prepacks' => [
            ['product_id' => 17, 'product_name' => 'Тесто'], ['product_id' => 18, 'product_name' => 'Соус'],
        ]], ($tool->handler)(new Args([]), $admin));
        $this->db->query("UPDATE {$table} SET is_active = 0");
        self::assertSame(['prepacks' => []], ($tool->handler)(new Args([]), $admin));
        self::assertSame([
            ['method' => 'menu.getPrepack', 'params' => ['product_id' => 23], 'http' => 'GET'],
            ['method' => 'menu.getPrepack', 'params' => ['product_id' => 17], 'http' => 'GET'],
            ['method' => 'menu.getPrepacks', 'params' => [], 'http' => 'GET'],
        ], $poster->calls);
    }

    private function addUser(string $email, ?string $permissions, int $active = 1): void
    {
        $this->db->query("INSERT INTO users (email, permissions_json, is_active) VALUES (?, ?, ?)", [$email, $permissions, $active]);
    }

    private function deleteUser(string $email): void
    {
        $this->db->query("DELETE FROM users WHERE email = ?", [$email]);
    }

    private function mcp(string $token, string $method = 'tools/list', array $params = []): ResponseInterface
    {
        $set = new class implements ToolsetInterface {
            public function tools(): array
            {
                return [
                    new Tool('plan', 'План', 'd', ['schedule'], ['day' => ['type' => 'string']], static fn () => ['ok' => 1]),
                    new Tool('money', 'Деньги', 'd', ['cashflow'], [], static fn () => ['ok' => 1]),
                ];
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/mcp')->withHeader('Authorization', 'Bearer ' . $token);
        $request->getBody()->write((string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]));
        return (new McpController(
            new TokenAuthenticator($this->tokens),
            new McpServer(new ToolRegistry([$set]), new CallLogRepository($this->db), new NullLogger()),
            new NullLogger(),
            'https://veranda.my',
        ))->handle($request, new Response());
    }

    /** @return list<string>|int инструменты или код отказа */
    private function toolsOf(string $token): array|int
    {
        $response = $this->mcp($token);
        return $response->getStatusCode() === 200
            ? array_column(json_decode((string) $response->getBody(), true)['result']['tools'], 'name')
            : $response->getStatusCode();
    }

    /** @return list<string> вывод каждого процесса */
    private function race(string $command, string $argument, int $count, ?callable $meanwhile = null): array
    {
        $start = microtime(true) + 1.0;
        $running = [];
        for ($i = 0; $i < $count; $i++) {
            $process = proc_open([PHP_BINARY, __DIR__ . '/worker.php', $command, $argument, (string) $start], [1 => ['pipe', 'w']], $pipes);
            $running[] = [$process, $pipes[1]];
        }
        time_sleep_until($start);
        if ($meanwhile !== null) $meanwhile();
        return array_map(static function (array $r): string {
            $out = (string) stream_get_contents($r[1]);
            self::assertSame(0, proc_close($r[0]));
            return $out;
        }, $running);
    }

    public function test_write_scope_is_explicit_and_only_own_token_can_change(): void
    {
        $token = (string) $this->tokens->issue('staff@example.com', 'x');
        $row = $this->tokens->find($token);
        self::assertSame(0, (int) $row['write_enabled']);
        self::assertFalse($this->tokens->setWrite($row['id'], 'other@example.com', true));
        self::assertTrue($this->tokens->setWrite($row['id'], 'staff@example.com', true));
        self::assertSame(1, (int) $this->tokens->find($token)['write_enabled']);
        self::assertTrue((new TokenAuthenticator($this->tokens))->authenticate('Bearer ' . $token)->writeEnabled);
        self::assertFalse($this->tokens->setWrite($row['id'], 'other@example.com', false));
        self::assertTrue($this->tokens->setWrite($row['id'], 'staff@example.com', false));
        self::assertFalse((new TokenAuthenticator($this->tokens))->authenticate('Bearer ' . $token)->writeEnabled);
    }

    public function test_staff_order_context_rechecks_live_permission_and_write_grant(): void
    {
        $this->addUser('orders@example.com', '{"neworder":1}');
        $token = (string)$this->tokens->issue('orders@example.com', 'manager');
        $auth = new TokenAuthenticator($this->tokens);
        $row = $this->tokens->find($token);
        self::assertTrue($this->tokens->setWrite($row['id'],'orders@example.com',true));
        $caller = $auth->authenticate('Bearer ' . $token);
        $context = new \App\Mcp\Services\StaffOrderContext($this->db);
        $user = $context->userId($caller, true);
        self::assertGreaterThan(0,$user);
        self::assertNull($context->claim($user,'staff-key-0001',hash('sha256','cart')));
        self::assertSame('check_required',$context->status($user,'staff-key-0001')['state']);
        $context->finish($user,'staff-key-0001',['state'=>'accepted']);
        self::assertSame('accepted',$context->status($user,'staff-key-0001')['state']);
        self::assertTrue($this->tokens->setWrite($row['id'],'orders@example.com',false));
        try {
            $context->userId($caller,true);
            self::fail('revoked write grant accepted');
        } catch (\App\Mcp\Domain\ToolError) {}
        self::assertSame($user,$context->userId($caller,false));
        $this->db->query("UPDATE users SET permissions_json = '{}' WHERE id = ?",[$user]);
        $this->expectException(\App\Mcp\Domain\ToolError::class);
        $context->userId($caller,false);
    }

    public function test_order_request_never_replays_and_is_owner_scoped(): void
    {
        $repo = new \App\Mcp\Repositories\OrderRequestRepository($this->db);
        $id = 'request-0001';
        $hash = hash('sha256', 'cart');
        self::assertNull($repo->claim(1, $id, $hash));
        self::assertSame('check_required', $repo->claim(1, $id, $hash)['state']);
        self::assertSame('not_found', $repo->status(2, $id)['state']);
        $result = ['request_id' => $id, 'state' => 'placed', 'order_id' => 123];
        $repo->finish(1, $id, $result);
        self::assertSame($result, $repo->claim(1, $id, $hash));
        $repo->finish(1, $id, ['state' => 'other']);
        self::assertSame($result, $repo->status(1, $id));
        self::assertNull($repo->claim(2, $id, $hash));
        try {
            $repo->claim(1, $id, hash('sha256', 'different cart'));
            self::fail('different payload accepted');
        } catch (\App\Mcp\Domain\ToolError) {
            self::assertSame($result, $repo->status(1, $id));
        }
    }

    public function test_own_guest_card_comes_only_from_the_employees_linked_telegram(): void
    {
        $context = new \App\Mcp\Services\StaffOrderContext($this->db);
        $id = (int) $this->db->query("SELECT id FROM {$this->db->t('users')} WHERE email = ?", ['staff@example.com'])->fetch()['id'];
        self::assertNull($context->ownGuestId($id));
        $this->db->query("UPDATE {$this->db->t('users')} SET telegram_user_id = ? WHERE id = ?", [555001, $id]);
        self::assertNull($context->ownGuestId($id));
        (new \App\Delivery\Repositories\MysqlGuestLinkRepository($this->db))->link(555001, 9);
        self::assertSame(9, $context->ownGuestId($id));
        (new \App\Delivery\Repositories\MysqlGuestLinkRepository($this->db))->unlink(555001);
    }

    public function test_guest_lookup_budget_is_per_employee_and_persistent(): void
    {
        $context = new \App\Mcp\Services\StaffOrderContext($this->db);
        $day = intdiv(time(), 86400) * 86400;
        $this->db->query("INSERT INTO mcp_guest_lookup_windows (user_id, window_kind, window_start, calls) VALUES (1, 'day', ?, 60)", [$day]);
        $context->reserveGuestLookup(2);
        $this->expectException(\App\Mcp\Domain\ToolError::class);
        $context->reserveGuestLookup(1);
    }

    public function test_only_explicit_not_sent_receipt_can_be_reserved_again(): void
    {
        $repo = new \App\Mcp\Repositories\OrderRequestRepository($this->db);
        $id = 'staff-retry-test'; $hash = hash('sha256','retry-cart');
        self::assertNull($repo->claim(1,$id,$hash));
        $repo->finish(1,$id,['state'=>'not_sent']);
        self::assertNull($repo->claim(1,$id,$hash));
        self::assertSame('check_required',$repo->claim(1,$id,$hash)['state']);
        $repo->finish(1,$id,['state'=>'check_required']);
        self::assertSame('check_required',$repo->claim(1,$id,$hash)['state']);
    }

    public function test_concurrent_staff_retries_reserve_only_once(): void
    {
        $repo = new \App\Mcp\Repositories\OrderRequestRepository($this->db);
        $id = 'staff-retry-race'; $hash = hash('sha256','retry-cart');
        self::assertNull($repo->claim(1,$id,$hash));
        $repo->finish(1,$id,['state'=>'not_sent']);
        $results = $this->race('staff-retry',$id,5);
        self::assertCount(1,array_filter($results,static fn($s)=>$s==='yes'));
        self::assertSame('check_required',$repo->status(1,$id)['state']);
    }

    public function test_concurrent_lookup_budget_cannot_be_exceeded(): void
    {
        $day = intdiv(time(), 86400) * 86400;
        $this->db->query("INSERT INTO mcp_guest_lookup_windows (user_id, window_kind, window_start, calls) VALUES (1, 'day', ?, 59)", [$day]);
        $results = $this->race('staff-lookup','1',5);
        self::assertCount(1,array_filter($results,static fn($s)=>$s==='yes'));
    }

    public function test_order_correlation_is_immutable_and_owner_scoped(): void
    {
        $repo = new \App\Mcp\Repositories\OrderRequestRepository($this->db);
        $hash = hash('sha256', 'same cart');
        self::assertNull($repo->claim(1, 'receipt-001', $hash));
        $repo->bindOrder(1, 'receipt-001', 111);
        self::assertSame(111, $repo->orderId(1, 'receipt-001'));
        self::assertNull($repo->orderId(2, 'receipt-001'));
        self::assertSame('check_required', $repo->claim(1, 'receipt-001', $hash)['state']);
        self::assertNull($repo->claim(1, 'receipt-002', $hash)); // separate explicit order
        $repo->bindOrder(1, 'receipt-002', 222);
        self::assertSame(222, $repo->orderId(1, 'receipt-002'));
        try {
            $repo->bindOrder(1, 'receipt-001', 333);
            self::fail('correlation replaced');
        } catch (\PDOException) {}
        self::assertSame(111, $repo->orderId(1, 'receipt-001'));
        try {
            $repo->bindOrder(2, 'receipt-001', 444);
            self::fail('foreign or nonexistent receipt bound');
        } catch (\App\Mcp\Domain\ToolError) {}
    }

    public function test_pickup_status_and_same_command_recover_after_mocked_crash(): void
    {
        $saved = [];
        foreach (['TMA_PICKUP' => 'true', 'TMA_CASH' => 'true', 'ONLINEORDER_MIN_ORDER_VND' => '0'] as $key => $value) {
            $saved[$key] = $_ENV[$key] ?? null;
            $_ENV[$key] = $value;
        }
        try {
            $this->addUser('buyer@example.com', '{"neworder":1}');
            $this->db->query("UPDATE users SET name = 'Synthetic Buyer', telegram_user_id = 5 WHERE email = 'buyer@example.com'");
            $token = (string) $this->tokens->issue('buyer@example.com', 'test');
            $this->tokens->setWrite($this->tokens->find($token)['id'], 'buyer@example.com', true);
            $caller = (new TokenAuthenticator($this->tokens))->authenticate('Bearer ' . $token);
            self::assertNotNull($caller);

            $links = new FakeLinks();
            $links->link(5, 1043);
            $dir = new FakeDirectory();
            $dir->clients[1043] = Fakes::posterClient(1043);
            $orders = new FakeOrders();
            $writer = new FakeWriter();
            $feed = new FakeFeed();
            $shop = new OnlineOrderConfig();
            $geo = new class implements GeocoderInterface {
                public function geocode(string $address): ?GeoPoint { return null; }
                public function reverse(GeoPoint $point): ?string { return null; }
            };
            $provider = new class implements DeliveryQuoteProviderInterface {
                public function name(): string { return 'mock'; }
                public function quote(GeoPoint $from, GeoPoint $to): DeliveryQuote { throw new \LogicException('pickup has no quote'); }
            };
            $placement = new OrderPlacementService(
                new GuestAccountService($dir, $links, new InitDataValidator('123:unit')),
                new GuestMenuService(new FakeMenu(Fakes::menu()), new FakeStats(), 15),
                new CartPricer(), new DeliveryQuoteService($shop, $geo, $provider),
                $writer, $orders, new StageNotifier($orders, new FakeNotifier()), new OrderAppConfig($shop), $feed,
            );
            $service = new SelfOrderService($this->db, $placement);
            $req = PlaceOrderRequest::fromInput(['items' => [['product_id' => 301, 'count' => 1]], 'mode' => 'pickup', 'pay' => 'cash']);
            $orders->failMarkPlaced = true;
            try {
                $service->place($caller, 'recover-001', $req, 95000);
                self::fail('mock crash expected');
            } catch (\RuntimeException $e) {
                self::assertSame('mock crash after Poster success', $e->getMessage());
            }
            self::assertCount(1, $writer->drafts);
            self::assertSame('check_required', $service->status($caller, 'recover-001')['state']);
            $feed->foundByMarker = 531;
            $status = $service->status($caller, 'recover-001');
            self::assertSame('placed', $status['state']);
            self::assertSame(531, $status['poster_incoming_id']);
            $receiptOnly = $status;
            unset($receiptOnly['guest_proof']);
            self::assertSame($receiptOnly, $service->place($caller, 'recover-001', $req, 95000));
            self::assertCount(1, $writer->drafts);

            $this->addUser('other@example.com', '{"neworder":1}');
            $this->db->query("UPDATE users SET telegram_user_id = 6 WHERE email = 'other@example.com'");
            $other = (new TokenAuthenticator($this->tokens))->authenticate('Bearer ' . $this->tokens->issue('other@example.com', 'test'));
            self::assertSame('not_found', $service->status($other, 'recover-001')['state']);

            // A second deliberate, identical order is not suppressed by cart contents.
            $orders->failMarkPlaced = false;
            $second = $service->place($caller, 'recover-002', $req, 95000);
            self::assertSame('placed', $second['state']);
            self::assertNotSame($status['order_id'], $second['order_id']);
            self::assertSame(532, $second['poster_incoming_id']);
            self::assertCount(2, $writer->drafts);
        } finally {
            foreach ($saved as $key => $value) {
                if ($value === null) unset($_ENV[$key]); else $_ENV[$key] = $value;
            }
        }
    }

    public function test_roles(): void
    {
        $this->addUser('admin@example.com', '{"admin":1}');
        $this->addUser('empty@example.com', '{}');
        $this->addUser('broken@example.com', '{oops');
        $this->addUser('off@example.com', '{"admin":1}', 0);

        self::assertSame(['plan'], $this->toolsOf((string) $this->tokens->issue('staff@example.com', 'x')));
        self::assertSame(['plan', 'money'], $this->toolsOf((string) $this->tokens->issue('admin@example.com', 'x')));
        self::assertSame([], $this->toolsOf((string) $this->tokens->issue('empty@example.com', 'x')));
        self::assertSame([], $this->toolsOf((string) $this->tokens->issue('broken@example.com', 'x')));
        foreach (['off@example.com', 'guest-or-blogger@example.com', ''] as $email) {
            self::assertNull($this->tokens->issue($email, 'x'), $email);
            self::assertNull($this->codes->issueCode('c', self::CALLBACK, self::CHALLENGE, $email), $email);
        }
        self::assertSame(401, $this->toolsOf('vrnd_mcp_' . str_repeat('0', 64)));
    }

    public function test_rights_are_taken_away_and_given_back(): void
    {
        $token = (string) $this->tokens->issue('staff@example.com', 'x');
        $this->db->query("UPDATE users SET permissions_json = '{}' WHERE email = 'staff@example.com'");
        self::assertSame([], $this->toolsOf($token));
        $denied = json_decode((string) $this->mcp($token, 'tools/call', ['name' => 'plan'])->getBody(), true);
        self::assertSame(-32602, $denied['error']['code']);
        $this->db->query("UPDATE users SET permissions_json = '{\"cashflow\":1}' WHERE email = 'staff@example.com'");
        self::assertSame(['money'], $this->toolsOf($token));
        $this->db->query("UPDATE users SET is_active = 0 WHERE email = 'staff@example.com'");
        self::assertSame(401, $this->toolsOf($token));
    }

    public function test_only_the_owner_or_admin_revokes(): void
    {
        $token = (string) $this->tokens->issue('staff@example.com', 'x');
        $id    = $this->tokens->find($token)['id'];
        self::assertFalse($this->tokens->revoke($id, 'other@example.com', 'other@example.com'));
        self::assertTrue($this->tokens->revoke($id, 'staff@example.com', 'staff@example.com'));
        self::assertFalse($this->tokens->revoke($id, 'staff@example.com', 'staff@example.com'));
        self::assertSame(401, $this->toolsOf($token));
    }

    public function test_old_token_and_code_do_not_come_back_with_the_same_email(): void
    {
        $token = (string) $this->tokens->issue('staff@example.com', 'x');
        $code  = (string) $this->codes->issueCode('c', self::CALLBACK, self::CHALLENGE, 'staff@example.com');
        // Без revokeAll: защита не должна зависеть от порядка запросов при удалении.
        $this->deleteUser('staff@example.com');
        self::assertSame(401, $this->toolsOf($token));
        $this->addUser('staff@example.com', '{"admin":1}');
        self::assertSame(401, $this->toolsOf($token));
        $row = $this->codes->consumeCode($code);
        self::assertNull($this->tokens->issue($row['user_email'], 'x', $row['user_id']));
    }

    public function test_tokens_issued_while_the_user_is_deleted_and_added_again(): void
    {
        $out = $this->race('issue', 'staff@example.com', 3, function (): void {
            for ($i = 0; $i < 20; $i++) {
                $this->deleteUser('staff@example.com');
                usleep(3000);
                $this->addUser('staff@example.com', '{"admin":1}');
                usleep(3000);
            }
        });
        $issued = array_values(array_filter(explode("\n", implode("\n", $out))));
        self::assertNotEmpty($issued);
        // Последнее удаление: ни один выданный раньше токен не подходит к новой записи.
        $this->deleteUser('staff@example.com');
        $this->addUser('staff@example.com', '{"admin":1}');
        foreach ($issued as $token) self::assertNull($this->tokens->find($token));
    }

    public function test_old_token_never_gets_rights_of_the_new_record_even_for_one_call(): void
    {
        $token = (string) $this->tokens->issue('staff@example.com', 'x');
        $out = $this->race('find', $token, 3, function (): void {
            for ($i = 0; $i < 40; $i++) {
                $this->db->transaction(function () use ($i): void {
                    $this->deleteUser('staff@example.com');
                    $this->addUser('staff@example.com', '{"admin":1}');
                });
                usleep(2000);
            }
        });
        // Сначала прежние права, потом отказ. Права новой записи (admin) не видны ни разу.
        foreach ($out as $seen) {
            self::assertStringNotContainsString('admin', $seen);
            self::assertStringEndsWith("none\n", $seen);
        }
    }

    public function test_one_code_used_by_many_at_once_works_once(): void
    {
        for ($round = 0; $round < 3; $round++) {
            $code = (string) $this->codes->issueCode('c', self::CALLBACK, self::CHALLENGE, 'staff@example.com');
            $out  = $this->race('consume', $code, 8);
            self::assertSame(1, count(array_keys($out, 'yes', true)), implode(',', $out));
        }
    }

    public function test_expired_code_is_refused_and_removed(): void
    {
        $code = (string) $this->codes->issueCode('c', self::CALLBACK, self::CHALLENGE, 'staff@example.com');
        $this->db->query("UPDATE mcp_oauth_codes SET expires_at = NOW() - INTERVAL 1 SECOND");
        self::assertNull($this->codes->consumeCode($code));
        $this->codes->issueCode('c', self::CALLBACK, self::CHALLENGE, 'staff@example.com');
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) n FROM mcp_oauth_codes")->fetch()['n']);
    }

    public function test_whole_sign_in_then_a_logged_call(): void
    {
        $oauth = new OAuthController($this->codes, $this->tokens, 'https://veranda.my');
        $post  = static fn (array $b) => (new ServerRequestFactory())->createServerRequest('POST', '/')
            ->withAttribute('user_email', 'staff@example.com')->withParsedBody($b);
        $client = json_decode((string) $oauth->register($post(['client_name' => 'Claude', 'redirect_uris' => [self::CALLBACK]]), new Response())->getBody(), true)['client_id'];
        $ask = ['client_id' => $client, 'redirect_uri' => self::CALLBACK, 'response_type' => 'code',
            'code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'resource' => 'https://veranda.my/mcp'];
        $oauth->authorize((new ServerRequestFactory())->createServerRequest('GET', '/')->withAttribute('user_email', 'staff@example.com')->withQueryParams($ask), new Response());
        $back = $oauth->authorize($post($ask + ['csrf' => $_SESSION['mcp_oauth_csrf'], 'decision' => 'allow']), new Response());
        parse_str((string) parse_url($back->getHeaderLine('Location'), PHP_URL_QUERY), $q);

        $answer = $oauth->token($post(['grant_type' => 'authorization_code', 'code' => $q['code'], 'client_id' => $client,
            'redirect_uri' => self::CALLBACK, 'code_verifier' => self::VERIFIER, 'resource' => 'https://veranda.my/mcp']), new Response());
        self::assertSame('no-store', $answer->getHeaderLine('Cache-Control'));
        $token = json_decode((string) $answer->getBody(), true)['access_token'];

        $this->mcp($token, 'tools/call', ['name' => 'plan', 'arguments' => ['day' => str_repeat('я', 500), 'secret' => 'x']]);
        $row = $this->db->query("SELECT * FROM mcp_calls")->fetch();
        self::assertSame(['staff@example.com', 'plan', 1], [$row['user_email'], $row['tool'], (int) $row['ok']]);
        self::assertSame(['day' => 'текст, знаков: 500'], json_decode($row['arguments_json'], true));
        self::assertStringNotContainsString($token, (string) json_encode($this->db->query("SELECT * FROM mcp_tokens")->fetchAll()));
    }
}
