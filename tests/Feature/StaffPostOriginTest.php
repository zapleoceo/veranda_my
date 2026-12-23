<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\KitchenOnlineController;
use App\Controllers\RawdataController;
use App\Controllers\ReservationsController;
use App\Services\KitchenOnlineService;
use App\Services\PosterReservationsService;
use App\Services\RawdataService;
use App\Services\ReservationMessagingService;
use App\Services\ReservationsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/** Пересинк, логическое закрытие и действия броней принимают POST только со своей страницы. */
final class StaffPostOriginTest extends TestCase
{
    private const HOST = 'https://veranda.test';
    private const BOOKING_ACTIONS = ['save_res', 'vposter', 'resend', 'toggle_deleted', 'res_table_update', 'res_soon_hours', 'res_preorder_min_per_guest', 'res_hall_rotate'];

    protected function setUp(): void
    {
        $_SESSION = ['user_email' => 'staff@example.com', 'user_permissions' => [
            'admin' => true, 'reservations' => true, 'kitchen_online' => true, 'vposter_button' => true,
        ]];
    }

    protected function tearDown(): void { $_SESSION = []; }

    /** @return array<string, array{array<string,string>, bool}> заголовки и пропуск */
    public static function sources(): array
    {
        return [
            'своя страница' => [['Origin' => self::HOST, 'Referer' => self::HOST . '/', 'Sec-Fetch-Site' => 'same-origin'], true],
            'только Origin' => [['Origin' => self::HOST], true],
            'только Referer' => [['Referer' => self::HOST . '/rawdata/?status=all'], true],
            'без Origin и Referer' => [[], true],
            'Origin: null, своя страница' => [['Origin' => 'null', 'Sec-Fetch-Site' => 'same-origin'], true],
            'чужой сайт' => [['Origin' => 'https://example.com', 'Sec-Fetch-Site' => 'cross-site'], false],
            'чужой сайт без Sec-Fetch' => [['Origin' => 'https://example.com'], false],
            'чужой сайт, только Referer' => [['Referer' => 'https://example.com/page'], false],
            'чужой поддомен' => [['Origin' => 'https://beta.veranda.test', 'Referer' => 'https://beta.veranda.test/', 'Sec-Fetch-Site' => 'same-site'], false],
            'похожий домен' => [['Origin' => 'https://veranda.test.example.com'], false],
            'без Origin, межсайтовый' => [['Sec-Fetch-Site' => 'cross-site'], false],
        ];
    }

    /** @param array<string,string> $headers @param array<string,string> $query @param array<string,mixed> $body */
    private function post(string $path, array $headers, array $query = [], array $body = []): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', self::HOST . $path)->withQueryParams($query)->withParsedBody($body);
        foreach ($headers as $name => $value) $request = $request->withHeader($name, $value);
        return $request;
    }

    /** @param array<string,string> $headers */
    #[DataProvider('sources')]
    public function test_resync(array $headers, bool $allowed): void
    {
        $service = $this->createMock(RawdataService::class);
        $service->expects($allowed ? $this->once() : $this->never())->method('startResync')->willReturn(1);
        $response = (new RawdataController($service))->index(
            $this->post('/rawdata/', $headers, [], ['resync' => '1', 'dateFrom' => '2030-01-01', 'dateTo' => '2030-01-01']), new Response());
        self::assertSame($allowed ? 302 : 403, $response->getStatusCode());
    }

    /** @param array<string,string> $headers */
    #[DataProvider('sources')]
    public function test_logical_close(array $headers, bool $allowed): void
    {
        $service = $this->createMock(KitchenOnlineService::class);
        $service->expects($allowed ? $this->once() : $this->never())->method('setLogicalClose')->with(false);
        $request = $this->post('/kitchen_online/', $headers, ['ajax' => '1', 'action' => 'set_logclose']);
        $request->getBody()->write('{"use":0}');
        self::assertSame($allowed ? 200 : 403, (new KitchenOnlineController($service))->index($request, new Response())->getStatusCode());
    }

    /** @param array<string,string> $headers */
    private function booking(string $action, array $headers, bool $reachesService): ResponseInterface
    {
        $reservations = $this->createMock(ReservationsService::class);
        $poster = $this->createMock(PosterReservationsService::class);
        $messaging = $this->createMock(ReservationMessagingService::class);
        if (!$reachesService) {
            foreach ([$reservations, $poster, $messaging] as $service) $service->expects($this->never())->method($this->anything());
        }
        return (new ReservationsController($reservations, $poster, $messaging))->index(
            $this->post('/reservations/', $headers, ['ajax' => $action], ['id' => '1', 'name' => 'Test', 'poster_table_id' => '']), new Response());
    }

    /** @param array<string,string> $headers */
    #[DataProvider('sources')]
    public function test_every_booking_action(array $headers, bool $allowed): void
    {
        foreach (self::BOOKING_ACTIONS as $action) {
            $response = $this->booking($action, $headers, $allowed);
            if ($allowed) {
                // Дальше действует логика самого действия — здесь важно, что отказа по источнику нет.
                self::assertNotSame(403, $response->getStatusCode(), $action);
            } else {
                self::assertSame(403, $response->getStatusCode(), $action);
                self::assertStringStartsWith('Forbidden: ', json_decode((string) $response->getBody(), true)['error'], $action);
            }
        }
    }

    public function test_reading_bookings_is_not_affected(): void
    {
        $reservations = $this->createMock(ReservationsService::class);
        $reservations->expects($this->once())->method('getReservation')->willReturn(['id' => 1]);
        $controller = new ReservationsController($reservations, $this->createMock(PosterReservationsService::class), $this->createMock(ReservationMessagingService::class));
        $request = (new ServerRequestFactory())->createServerRequest('GET', self::HOST . '/reservations/')
            ->withQueryParams(['ajax' => 'get_res', 'id' => '1'])->withHeader('Referer', 'https://example.com/');
        self::assertSame(200, $controller->index($request, new Response())->getStatusCode());
    }
}
