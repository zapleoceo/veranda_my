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

    public static function emptyOrInvalidSets(): array
    {
        return [
            'NULL' => [null], 'пустая строка' => [''], 'пробелы' => ['  '], 'битый JSON' => ['{"admin":'],
            'null' => ['null'], 'true' => ['true'], 'число' => ['1'], 'строка' => ['"admin"'],
            'пустой объект' => ['{}'], 'пустой массив' => ['[]'],
            'массив значений' => ['[1,1,1]'], 'массив имён' => ['["admin","reservations"]'], 'вложенный набор' => ['[{"admin":1}]'],
            'только незнакомые ключи' => ['{"unknown":1,"Admin":1," admin":1}'],
        ];
    }

    #[DataProvider('emptyOrInvalidSets')]
    public function test_empty_or_invalid_set_gives_no_rights_at_all(?string $json): void
    {
        $rights = UserPermissionsService::effective($json);
        self::assertCount(20, $rights);
        self::assertSame([], array_filter($rights));
        self::assertSame(403, $this->open($this->service(['is_active' => 1, 'permissions_json' => $json]))->getStatusCode());
        self::assertSame('staff@example.com', $_SESSION['user_email'], 'вход остаётся, прав нет');
    }

    public static function unsupportedValues(): array
    {
        return array_map(static fn (string $v): array => [$v], [
            'null' => 'null', 'строка true' => '"true"', 'строка false' => '"false"', 'yes' => '"yes"', 'on' => '"on"',
            'пустая строка' => '""', 'строка с пробелом' => '" 1"', 'два' => '2', 'минус один' => '-1', 'дробь' => '1.0',
            'массив' => '[1]', 'пустой массив' => '[]', 'объект' => '{"value":1}',
        ]);
    }

    #[DataProvider('unsupportedValues')]
    public function test_unsupported_value_gives_neither_the_right_nor_what_it_implies(string $value): void
    {
        $on = static fn (string $json): array => array_keys(array_filter(UserPermissionsService::effective($json)));
        self::assertSame([], $on('{"admin":' . $value . ',"exclude_toggle":' . $value . ',"schedule":' . $value . '}'));
        self::assertSame(['schedule'], $on('{"admin":' . $value . ',"schedule":1}'), 'остальные права набора действуют');
    }

    public function test_valid_stored_formats_are_equal(): void
    {
        $keys = array_keys(UserPermissionsService::effective(null));
        foreach ($keys as $key) {
            // Полный набор — так его пишет /admin/access.
            $expected = null;
            foreach ([[1, 0], [true, false], ['1', '0']] as [$yes, $no]) {
                $set = array_fill_keys($keys, $no);
                $set[$key] = $yes;
                $rights = UserPermissionsService::effective((string) json_encode($set));
                self::assertTrue($rights[$key], $key);
                $expected ??= $rights;
                self::assertSame($expected, $rights, $key);
            }
            // Старые наборы без новых ключей: отсутствующий ключ равен снятой галочке.
            self::assertSame($expected, UserPermissionsService::effective((string) json_encode([$key => 1])), $key);
        }
        self::assertSame([], array_filter(UserPermissionsService::effective((string) json_encode(array_fill_keys($keys, 0)))));
    }

    public function test_rights_matrix(): void
    {
        $on = static fn (string $json): array => array_keys(array_filter(UserPermissionsService::effective($json)));

        self::assertSame(['schedule'], $on('{"schedule":1}'));
        self::assertSame(['telegram_ack'], $on('{"telegram_ack":1}'));
        self::assertSame(['exclude_toggle', 'telegram_ack'], $on('{"exclude_toggle":1,"telegram_ack":0}'));
        self::assertSame([
            'dashboard', 'rawdata', 'kitchen_online', 'errors', 'zapara', 'admin', 'roma', 'banya', 'employees',
            'schedule', 'reservations', 'bloggers', 'cashflow', 'neworder',
        ], $on('{"admin":1}'), 'admin не даёт payday, vposter_button и права бота');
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
