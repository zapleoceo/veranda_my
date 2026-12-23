<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\Database;
use App\Middleware\AuthMiddleware;
use App\Middleware\RequirePermission;
use App\Services\UserPermissionsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/** Сотрудник действует — проверяется на каждом запросе; сбой базы не даёт прав и не снимает вход. */
final class StaffAccessCheckTest extends TestCase
{
    private const STAFF = ['user_email' => 'staff@example.com', 'user_name' => 'Staff', 'blogger_client_id' => 7];

    private int $queries = 0;

    protected function setUp(): void { $_SESSION = self::STAFF; }
    protected function tearDown(): void { $_SESSION = []; }

    /** @param array<string,mixed>|false|\Throwable $row */
    private function service(array|false|\Throwable $row): UserPermissionsService
    {
        $statement = $this->createMock(\PDOStatement::class);
        if (!$row instanceof \Throwable) $statement->method('fetch')->willReturn($row);
        $db = $this->createMock(Database::class);
        $db->method('t')->willReturn('users');
        $db->method('query')->willReturnCallback(function () use ($row, $statement) {
            $this->queries++;
            if ($row instanceof \Throwable) throw $row;
            return $statement;
        });
        return new UserPermissionsService($db);
    }

    private function open(UserPermissionsService $service, bool $json = false): ResponseInterface
    {
        $page = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { return new Response(204); }
        };
        $gate = new class($page) implements RequestHandlerInterface {
            public function __construct(private RequestHandlerInterface $page) {}
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return RequirePermission::for('schedule')->process($request, $this->page);
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/schedule');
        if ($json) $request = $request->withHeader('Accept', 'application/json');
        return (new AuthMiddleware(new ResponseFactory(), $service))->process($request, $gate);
    }

    public function test_active_employee_passes_with_one_query_per_request(): void
    {
        $service = $this->service(['is_active' => 1, 'permissions_json' => '{"schedule":1}']);
        self::assertSame(204, $this->open($service)->getStatusCode());
        self::assertSame(1, $this->queries);
        self::assertSame(204, $this->open($service)->getStatusCode());
        self::assertSame(2, $this->queries);
    }

    public function test_revoked_right_works_from_the_next_request(): void
    {
        self::assertSame(204, $this->open($this->service(['is_active' => '1', 'permissions_json' => '{"schedule":1}']))->getStatusCode());
        self::assertSame(403, $this->open($this->service(['is_active' => '1', 'permissions_json' => '{"schedule":0}']))->getStatusCode());
        self::assertSame('staff@example.com', $_SESSION['user_email']);
    }

    public static function goneEmployees(): array
    {
        return ['отключён' => [['is_active' => 0, 'permissions_json' => '{"admin":1}']], 'удалён' => [false]];
    }

    #[DataProvider('goneEmployees')]
    public function test_inactive_or_missing_employee_is_signed_out_but_blogger_stays(array|false $row): void
    {
        foreach ([[false, 302], [true, 401]] as [$json, $code]) {
            $_SESSION = self::STAFF + ['user_permissions' => ['admin' => true, 'schedule' => true]];
            $response = $this->open($this->service($row), $json);
            self::assertSame($code, $response->getStatusCode());
            if (!$json) self::assertSame('/login', $response->getHeaderLine('Location'));
            self::assertArrayNotHasKey('user_email', $_SESSION);
            self::assertArrayNotHasKey('user_permissions', $_SESSION);
            self::assertSame(7, $_SESSION['blogger_client_id']);
        }
    }

    public function test_database_failure_shows_a_clear_error_and_keeps_the_sign_in(): void
    {
        $noConnection = new UserPermissionsService(static fn () => throw new \RuntimeException('no connection'));
        foreach ([$this->service(new \PDOException('gone away')), $noConnection] as $service) {
            $page = $this->open($service);
            self::assertSame(503, $page->getStatusCode());
            self::assertSame('30', $page->getHeaderLine('Retry-After'));
            self::assertStringContainsString('text/html', $page->getHeaderLine('Content-Type'));
            self::assertStringContainsString('временно не отвечает', (string) $page->getBody());

            $json = $this->open($service, true);
            self::assertSame(503, $json->getStatusCode());
            self::assertFalse(json_decode((string) $json->getBody(), true)['ok']);
            self::assertStringNotContainsString('gone away', (string) $page->getBody() . $json->getBody());
        }
        self::assertSame(self::STAFF, $_SESSION);
    }

    public static function unreadable(): array
    {
        return ['пусто' => [''], 'NULL' => [null], 'битый JSON' => ['{"admin":'], 'не объект' => ['1']];
    }

    #[DataProvider('unreadable')]
    public function test_unreadable_rights_give_nothing(?string $json): void
    {
        self::assertSame([], array_filter(UserPermissionsService::effective($json)));
    }

    public function test_rights_matrix_is_unchanged(): void
    {
        $on = static fn (string $json): array => array_keys(array_filter(UserPermissionsService::effective($json)));

        self::assertSame(['dashboard', 'rawdata', 'kitchen_online', 'exclude_toggle', 'telegram_ack'], $on('{}'));
        self::assertSame(['schedule'], $on('{"dashboard":0,"rawdata":0,"kitchen_online":0,"exclude_toggle":0,"schedule":1}'));
        self::assertSame(['telegram_ack'], $on('{"dashboard":0,"rawdata":0,"kitchen_online":0,"exclude_toggle":0,"telegram_ack":1}'));
        self::assertSame([
            'dashboard', 'rawdata', 'kitchen_online', 'errors', 'zapara', 'admin', 'roma', 'banya', 'employees',
            'schedule', 'reservations', 'bloggers', 'cashflow', 'neworder',
        ], $on('{"admin":1,"exclude_toggle":0}'), 'admin не даёт payday, vposter_button и права бота');
        self::assertArrayNotHasKey('unknown', UserPermissionsService::effective('{"unknown":1}'));
    }

    public function test_legacy_pages_do_not_grant_rights_on_their_own(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/auth_check.php');
        self::assertStringNotContainsString('permissions_json', $src);
        self::assertDoesNotMatchRegularExpression("/\\\$_SESSION\['user_permissions'\]\s*=/", $src);
        self::assertStringContainsString('return is_array($perms) && !empty($perms[$perm]);', $src);
    }

    public function test_booking_debug_mode_rechecks_the_employee(): void
    {
        require_once dirname(__DIR__, 2) . '/tr3/api_poster.php';
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
        $try = function (array|false|\Throwable $row): bool {
            $_SESSION = self::STAFF + ['user_permissions' => ['admin' => true]];
            return tr3_debug_access_allowed($this->service($row)->loadIntoSession(...));
        };
        self::assertTrue($try(['is_active' => 1, 'permissions_json' => '{"reservations":1}']));
        self::assertFalse($try(['is_active' => 1, 'permissions_json' => '{"reservations":0}']));
        self::assertFalse($try(['is_active' => 0, 'permissions_json' => '{"admin":1}']));
        self::assertFalse($try(new \PDOException('gone away')));
    }
}
