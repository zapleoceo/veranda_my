<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Http\McpController;
use App\Mcp\Services\McpServer;
use App\Mcp\Services\TokenAuthenticator;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\ReservationTools;
use App\Services\ReservationsService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require_once __DIR__ . '/Fakes.php';

final class ReservationToolsTest extends TestCase
{
    private FakeTokens $tokens;
    private string $token;
    private string $rights = '{"reservations":1}';
    private McpController $controller;

    private function configure(ReservationsService $service): void
    {
        $this->tokens = new FakeTokens();
        $this->tokens->permissionsOf = fn (): string => $this->rights;
        $this->token = $this->tokens->issue('staff@example.test', 'read-only');
        $tools = new ReservationTools(static fn (string $id) => $service);
        $this->controller = new McpController(
            new TokenAuthenticator($this->tokens),
            new McpServer(new ToolRegistry([$tools]), new FakeLog(), new NullLogger()),
            new NullLogger(),
            'https://example.test',
        );
    }

    private function rpc(string $method, array $params = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/mcp')
            ->withHeader('Authorization', 'Bearer ' . $this->token);
        $request->getBody()->write((string) json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
        ]));
        $response = $this->controller->handle($request, new Response());
        self::assertSame(200, $response->getStatusCode());
        return json_decode((string) $response->getBody(), true);
    }

    private function names(): array
    {
        return array_column($this->rpc('tools/list')['result']['tools'], 'name');
    }

    private function get(array $arguments): array
    {
        return $this->rpc('tools/call', ['name' => 'reservation_get', 'arguments' => $arguments]);
    }

    public function test_read_only_token_can_read_only_the_existing_projection_and_role_revocation_is_immediate(): void
    {
        $safe = [
            'id' => 7, 'start_time' => '2026-12-20 19:00:00', 'duration' => 90,
            'guests' => 2, 'table_num' => '4', 'table_label' => '4', 'hall_id' => 2,
            'total_amount' => 0, 'lang' => 'en', 'is_poster_pushed' => 0,
            'poster_id' => null, 'created_at' => '2026-12-20 18:00:00',
        ];
        $row = $safe + [
            'name' => 'synthetic', 'phone' => 'fake', 'whatsapp_phone' => 'fake',
            'zalo_phone' => 'fake', 'zalo_user_id' => 'fake', 'tg_user_id' => 9,
            'tg_username' => 'fake', 'comment' => 'private', 'preorder_text' => 'private',
            'preorder_ru' => 'private', 'qr_code' => 'private', 'qr_url' => 'private',
            'deleted_at' => null, 'deleted_by' => null, 'spot_id' => 1,
        ];
        $service = $this->createMock(ReservationsService::class);
        $service->expects(self::exactly(2))->method('getReservation')->with(7)->willReturn($row);
        $this->configure($service);

        self::assertSame(['reservations_list', 'reservation_get'], $this->names());
        $answer = $this->get(['reservation_id' => 7])['result'];
        self::assertFalse($answer['isError']);
        self::assertSame(['reservation' => $safe], json_decode($answer['content'][0]['text'], true));

        $this->rights = '{"vposter_button":1}';
        self::assertSame([], $this->names());
        self::assertSame(-32602, $this->get(['reservation_id' => 7])['error']['code']);

        $this->rights = '{"admin":1}';
        self::assertContains('reservation_get', $this->names());
        self::assertFalse($this->get(['reservation_id' => 7])['result']['isError']);

        $this->rights = '{}';
        self::assertSame([], $this->names());
        self::assertSame(-32602, $this->get(['reservation_id' => 7])['error']['code']);
    }

    public function test_invalid_ids_do_not_touch_service_and_deleted_rows_are_indistinguishable_from_missing(): void
    {
        $service = $this->createMock(ReservationsService::class);
        $service->expects(self::exactly(3))->method('getReservation')
            ->willReturnMap([
                [7, null],
                [8, ['id' => 8, 'deleted_at' => '2026-12-22 00:00:00']],
                [9, ['id' => 9]], // Fail closed for an unexpected record shape.
            ]);
        $this->configure($service);

        foreach ([[], ['reservation_id' => 0], ['reservation_id' => -1],
            ['reservation_id' => true], ['reservation_id' => 'bad'], ['reservation_id' => 1.25],
            ['reservation_id' => []], ['reservation_id' => null]] as $arguments) {
            self::assertTrue($this->get($arguments)['result']['isError']);
        }
        $missing = $this->get(['reservation_id' => 7])['result'];
        self::assertTrue($missing['isError']);
        self::assertSame('Reservation not found.', $missing['content'][0]['text']);
        self::assertSame($missing, $this->get(['reservation_id' => 8])['result']);
        self::assertSame($missing, $this->get(['reservation_id' => 9])['result']);
    }
}
