<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Classes\PosterAPI;
use App\Infrastructure\Database;
use App\Mcp\Http\McpController;
use App\Mcp\Services\McpServer;
use App\Mcp\Services\ReservationLayoutReader;
use App\Mcp\Services\TokenAuthenticator;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\ReservationLayoutTools;
use App\Payday3\Contracts\PosterApiProviderInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require_once __DIR__ . '/Fakes.php';

final class ReservationLayoutToolsTest extends TestCase
{
    private string $rights = '{"reservations":1,"vposter_button":1}';
    private string $token;
    private McpController $controller;
    private int $resolved = 0;

    private function configure(PosterApiProviderInterface $provider, Database $db, string $configuredSpot = '2'): void
    {
        $tokens = new FakeTokens();
        $tokens->permissionsOf = fn (): string => $this->rights;
        $this->token = $tokens->issue('fixture@example.test', 'read-only');
        $tools = new ReservationLayoutTools(function (string $id) use ($provider, $db, $configuredSpot): object {
            self::assertSame(ReservationLayoutReader::class, $id);
            $this->resolved++;
            return new ReservationLayoutReader($provider, $db, $configuredSpot);
        });
        $this->controller = new McpController(
            new TokenAuthenticator($tokens),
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

    private function call(string $name, array $arguments): array
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments]);
    }

    private function answer(string $name, array $arguments): array
    {
        $result = $this->call($name, $arguments)['result'];
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        return json_decode($result['content'][0]['text'], true);
    }

    public function test_compound_rights_and_revocation_apply_to_catalog_and_calls(): void
    {
        $provider = $this->createMock(PosterApiProviderInterface::class);
        $provider->expects(self::never())->method('client');
        $db = $this->createMock(Database::class);
        $db->expects(self::never())->method('query');
        $this->configure($provider, $db);

        foreach (['{}', '{"reservations":1}', '{"vposter_button":1}', '{"neworder":1}'] as $rights) {
            $this->rights = $rights;
            self::assertSame([], $this->rpc('tools/list')['result']['tools']);
            self::assertSame(-32602, $this->call('reservation_halls', ['spot_id' => 2])['error']['code']);
            self::assertSame(-32602, $this->call('reservation_tables', ['spot_id' => 2, 'hall_id' => 3])['error']['code']);
        }
        foreach (['{"admin":1}', '{"reservations":1,"vposter_button":1}'] as $rights) {
            $this->rights = $rights;
            $tools = $this->rpc('tools/list')['result']['tools'];
            self::assertSame(['reservation_halls', 'reservation_tables'], array_column($tools, 'name'));
            foreach ($tools as $tool) self::assertTrue($tool['annotations']['readOnlyHint']);
        }
        $this->rights = '{"reservations":1}';
        self::assertSame([], $this->rpc('tools/list')['result']['tools']);
        self::assertSame(-32602, $this->call('reservation_halls', ['spot_id' => 2])['error']['code']);
        self::assertSame(0, $this->resolved);
    }

    public function test_reads_use_only_scoped_get_and_select_and_allowlisted_projection(): void
    {
        $halls = [
            ['spot_id' => '2', 'hall_id' => '5', 'hall_name' => 'Terrace', 'private' => 'secret'],
            ['spot_id' => 2, 'hall_id' => 3, 'hall_name' => 'Garden'],
            ['spot_id' => 9, 'hall_id' => 3, 'hall_name' => 'Foreign'],
            ['spot_id' => 2, 'hall_id' => 8, 'hall_name' => 'Deleted', 'delete' => '1'],
            ['hall_id' => 6, 'hall_name' => 'Unproven'],
        ];
        $tables = [
            ['spot_id' => 2, 'hall_id' => 3, 'table_id' => 7, 'table_title' => 'Seven', 'table_num' => '7', 'phone' => 'private'],
            ['hall_id' => '3', 'table_id' => 8, 'table_title' => 'Eight', 'table_num' => '8'],
            ['spot_id' => 9, 'hall_id' => 3, 'table_id' => 9],
            ['spot_id' => 2, 'hall_id' => 5, 'table_id' => 10],
            ['spot_id' => 2, 'hall_id' => 3, 'table_id' => 11, 'delete' => 1],
            ['spot_id' => 2, 'table_id' => 12],
        ];
        $api = $this->createMock(PosterAPI::class);
        $calls = [];
        $api->expects(self::exactly(3))->method('request')
            ->willReturnCallback(static function ($method, $params, $httpMethod) use (&$calls, $halls, $tables) {
                $calls[] = [$method, $params, $httpMethod];
                return $method === 'spots.getSpotTablesHalls' ? $halls : $tables;
            });
        $provider = $this->createMock(PosterApiProviderInterface::class);
        $provider->expects(self::exactly(3))->method('client')->willReturn($api);
        $db = $this->createMock(Database::class);
        $db->expects(self::once())->method('t')->with('reservation_table_settings')->willReturn('reservation_table_settings_test');
        $db->expects(self::never())->method('transaction');
        $db->expects(self::never())->method('getPdo');
        $stmt = $this->createMock(\PDOStatement::class);
        $stmt->expects(self::once())->method('fetchAll')->willReturn([
            ['poster_table_id' => 7, 'scheme_num' => 77, 'display_name' => 'Seven custom', 'bookable' => 1, 'ignored' => 'private'],
            ['poster_table_id' => 99, 'scheme_num' => 99, 'display_name' => 'Orphan', 'bookable' => 1],
        ]);
        $db->expects(self::once())->method('query')->willReturnCallback(static function ($sql, $params) use ($stmt) {
            self::assertSame('SELECT poster_table_id, scheme_num, display_name, bookable FROM reservation_table_settings_test WHERE spot_id = ? AND hall_id = ?', preg_replace('/\s+/', ' ', trim($sql)));
            self::assertSame([2, 3], $params);
            return $stmt;
        });
        $this->configure($provider, $db);

        self::assertSame(['spot_id' => 2, 'halls' => [
            ['hall_id' => 3, 'hall_name' => 'Garden'],
            ['hall_id' => 5, 'hall_name' => 'Terrace'],
        ]], $this->answer('reservation_halls', ['spot_id' => 2]));
        self::assertSame(['spot_id' => 2, 'hall_id' => 3, 'tables' => [
            ['poster_table_id' => 7, 'label' => 'Seven custom', 'scheme_num' => 77, 'display_name' => 'Seven custom',
                'table_title' => 'Seven', 'table_num' => '7', 'bookable' => 1],
            ['poster_table_id' => 8, 'label' => 'Eight', 'scheme_num' => null, 'display_name' => '',
                'table_title' => 'Eight', 'table_num' => '8', 'bookable' => null],
        ]], $this->answer('reservation_tables', ['spot_id' => 2, 'hall_id' => 3]));
        self::assertSame([
            ['spots.getSpotTablesHalls', ['spot_id' => 2], 'GET'],
            ['spots.getSpotTablesHalls', ['spot_id' => 2], 'GET'],
            ['spots.getTableHallTables', ['spot_id' => 2, 'hall_id' => 3, 'without_deleted' => 1], 'GET'],
        ], $calls);
    }

    public function test_invalid_and_foreign_spots_and_halls_fail_closed_before_reading_tables(): void
    {
        $api = $this->createMock(PosterAPI::class);
        $api->expects(self::once())->method('request')
            ->with('spots.getSpotTablesHalls', ['spot_id' => 2], 'GET')
            ->willReturn([['spot_id' => 9, 'hall_id' => 3, 'hall_name' => 'Foreign']]);
        $provider = $this->createMock(PosterApiProviderInterface::class);
        $provider->expects(self::once())->method('client')->willReturn($api);
        $db = $this->createMock(Database::class);
        $db->expects(self::never())->method('query');
        $this->configure($provider, $db);

        foreach ([[], ['spot_id' => 0], ['spot_id' => true], ['spot_id' => 9]] as $args) {
            self::assertTrue($this->call('reservation_halls', $args)['result']['isError']);
        }
        foreach ([['spot_id' => 2], ['spot_id' => 2, 'hall_id' => 0], ['spot_id' => 9, 'hall_id' => 3],
            ['spot_id' => 2, 'hall_id' => 3]] as $args) {
            self::assertTrue($this->call('reservation_tables', $args)['result']['isError']);
        }
    }

    public function test_unconfigured_spot_never_falls_back_to_another_restaurant(): void
    {
        $provider = $this->createMock(PosterApiProviderInterface::class);
        $provider->expects(self::never())->method('client');
        $db = $this->createMock(Database::class);
        $db->expects(self::never())->method('query');
        $this->configure($provider, $db, '');
        self::assertTrue($this->call('reservation_halls', ['spot_id' => 1])['result']['isError']);
    }
}
