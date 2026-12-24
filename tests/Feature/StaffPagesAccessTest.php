<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\KitchenOnlineController;
use App\Controllers\RawdataController;
use App\Infrastructure\Database;
use App\Middleware\AuthMiddleware;
use App\Services\KitchenOnlineService;
use App\Services\RawdataService;
use App\Services\UserPermissionsService;
use DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/** Права на «Брони» (страница и каждое действие), пересинк и переключатель закрытия чеков. */
final class StaffPagesAccessTest extends TestCase
{
    protected function setUp(): void { $_SESSION = []; }
    protected function tearDown(): void { $_SESSION = []; }

    /** @param array<string,mixed> $permissions */
    private function reservations(string $method, string $query, array $permissions, bool $json = false): int
    {
        $_SESSION = ['user_email' => 'staff@example.com'];
        $statement = $this->createMock(\PDOStatement::class);
        $statement->method('fetch')->willReturn(['permissions_json' => json_encode($permissions), 'is_active' => 1]);
        $db = $this->createMock(Database::class);
        $db->method('t')->willReturn('users');
        $db->method('query')->willReturn($statement);
        $container = new Container();
        $container->set(AuthMiddleware::class, new AuthMiddleware(new ResponseFactory(), new UserPermissionsService($db)));
        $app = AppFactory::create(container: $container);
        require dirname(__DIR__, 2) . '/src/Bootstrap/routes.php';
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $route->setCallable(fn ($request, $response) => $response->withStatus(204));
        }
        parse_str($query, $params);
        $request = (new ServerRequestFactory())->createServerRequest($method, '/reservations' . ($query !== '' ? '?' . $query : ''))
            ->withQueryParams($params);
        if ($json) $request = $request->withHeader('Accept', 'application/json');
        return $app->handle($request)->getStatusCode();
    }

    public static function reservationActions(): iterable
    {
        yield 'page' => ['GET', ''];
        foreach (['get_res', 'res_halls_list', 'res_hall_tables_list', 'res_hall_data'] as $a) yield $a => ['GET', "ajax={$a}"];
        foreach (['save_res', 'vposter', 'resend', 'toggle_deleted', 'res_table_update', 'res_soon_hours', 'res_preorder_min_per_guest', 'res_hall_rotate'] as $a) yield $a => ['POST', "ajax={$a}"];
    }

    #[DataProvider('reservationActions')]
    public function test_reservations_need_the_reservations_right_or_admin(string $method, string $query): void
    {
        self::assertSame(403, $this->reservations($method, $query, ['dashboard' => 1, 'schedule' => 1]));
        self::assertSame(403, $this->reservations($method, $query, ['schedule' => 1], true));
        self::assertSame(204, $this->reservations($method, $query, ['reservations' => 1]));
        self::assertSame(204, $this->reservations($method, $query, ['admin' => 1]));
    }

    /** @param array<string,mixed> $permissions */
    private function resync(string $method, array $permissions, RawdataService $service): Response
    {
        $_SESSION = ['user_permissions' => $permissions];
        $fields = ['resync' => '1', 'dateFrom' => '2030-01-01', 'dateTo' => '2030-01-02', 'status' => 'all'];
        $request = (new ServerRequestFactory())->createServerRequest($method, 'https://veranda.test/rawdata/');
        $request = $method === 'POST' ? $request->withParsedBody($fields) : $request->withQueryParams($fields);
        return (new RawdataController($service))->index($request, new Response());
    }

    public function test_resync_is_refused_without_admin_or_post(): void
    {
        $service = $this->createMock(RawdataService::class);
        $service->expects($this->never())->method('startResync');

        self::assertSame(403, $this->resync('POST', ['rawdata' => true], $service)->getStatusCode());
        self::assertSame(403, $this->resync('GET', ['rawdata' => true], $service)->getStatusCode());
        $get = $this->resync('GET', ['admin' => true], $service);
        self::assertSame(405, $get->getStatusCode());
        self::assertSame('POST', $get->getHeaderLine('Allow'));
    }

    public function test_admin_starts_resync_with_the_form_dates_and_returns_to_the_filters(): void
    {
        $service = $this->createMock(RawdataService::class);
        $service->expects($this->once())->method('startResync')->with('2030-01-01', '2030-01-02')->willReturn(1);

        $response = $this->resync('POST', ['admin' => true], $service);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/rawdata/?dateFrom=2030-01-01&dateTo=2030-01-02&status=all&resync_started=1', $response->getHeaderLine('Location'));
    }

    public function test_resync_control_is_shown_to_admin_and_the_script_posts_it(): void
    {
        foreach ([true, false] as $admin) {
            $_SESSION = ['user_permissions' => ['admin' => $admin, 'rawdata' => true]];
            $service = $this->createMock(RawdataService::class);
            $html = (string) (new RawdataController($service))
                ->index((new ServerRequestFactory())->createServerRequest('GET', '/rawdata'), new Response())->getBody();
            self::assertSame($admin, str_contains($html, 'name="resync"'));
            // Адрес без завершающего «/» сервер отдаёт через 301, и POST теряется.
            self::assertStringContainsString('id="rawdataFilters" action="/rawdata/"', $html);
        }
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/rawdata.js');
        self::assertStringContainsString("form.method = resync.checked ? 'post' : 'get'", $js);
    }

    /** Скрипты трёх страниц отправляют запросы только на адреса с завершающим «/». */
    public function test_page_scripts_use_addresses_that_are_not_redirected(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['assets/js/rawdata.js', 'assets/js/kitchen_online.js', 'reservations/assets/js/reservations.js', 'reservations/assets/js/reservations_hall.js'] as $file) {
            $js = (string) file_get_contents("{$root}/{$file}");
            self::assertDoesNotMatchRegularExpression('~fetch\([`\'"]/(rawdata|kitchen_online|reservations)[`\'"?]~', $js, $file);
        }
        self::assertStringContainsString('fetch(`/kitchen_online/?', (string) file_get_contents("{$root}/assets/js/kitchen_online.js"));
    }

    public static function switchRequests(): array
    {
        return [
            'GET' => ['GET', ['kitchen_online' => true], 405, null],
            'нет права' => ['POST', ['rawdata' => true], 403, null],
            'прав нет в сессии' => ['POST', null, 403, null],
            'включить' => ['POST', ['kitchen_online' => true], 200, true],
            'выключить' => ['POST', ['kitchen_online' => true], 200, false],
        ];
    }

    #[DataProvider('switchRequests')]
    public function test_logical_close_switch(string $method, ?array $permissions, int $code, ?bool $saved): void
    {
        $_SESSION = $permissions === null ? [] : ['user_permissions' => $permissions];
        $service = $this->createMock(KitchenOnlineService::class);
        $service->expects($saved === null ? $this->never() : $this->once())->method('setLogicalClose')->with($saved);
        $request = (new ServerRequestFactory())->createServerRequest($method, 'https://veranda.test/kitchen_online/')
            ->withQueryParams(['ajax' => '1', 'action' => 'set_logclose']);
        $request->getBody()->write((string) json_encode(['use' => $saved ? 1 : 0]));

        self::assertSame($code, (new KitchenOnlineController($service))->index($request, new Response())->getStatusCode());
    }
}
