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
            self::assertSame('SELECT poster_table_id, scheme_num, display_name, bookable FROM reservation_table_settings_test WHERE spot_id = ? AND hall_id = ? LIMIT 201', preg_replace('/\s+/', ' ', trim($sql)));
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
    /** @param list<array{0:string,1:array,2:mixed}> $responses */
    private function configureResponses(array $responses, ?array $settings = null, string $configuredSpot = '2'): void
    {
        $api = $this->createMock(PosterAPI::class);
        $api->expects(self::exactly(count($responses)))->method('request')
            ->willReturnCallback(static function ($method, $params, $httpMethod) use (&$responses) {
                [$expectedMethod, $expectedParams, $response] = array_shift($responses);
                self::assertSame([$expectedMethod, $expectedParams, 'GET'], [$method, $params, $httpMethod]);
                if ($response instanceof \Throwable) throw $response;
                return $response;
            });
        $provider = $this->createMock(PosterApiProviderInterface::class);
        $provider->expects(self::exactly(count($responses)))->method('client')->willReturn($api);
        $db = $this->createMock(Database::class);
        $db->expects(self::never())->method('getPdo');
        $db->expects(self::never())->method('transaction');
        if ($settings === null) {
            $db->expects(self::never())->method('query');
        } else {
            $db->expects(self::once())->method('t')->with('reservation_table_settings')->willReturn('settings_test');
            $stmt = $this->createMock(\PDOStatement::class);
            $stmt->expects(self::once())->method('fetchAll')->willReturn($settings);
            $db->expects(self::once())->method('query')->willReturnCallback(static function ($sql, $params) use ($stmt) {
                self::assertSame(
                    'SELECT poster_table_id, scheme_num, display_name, bookable FROM settings_test WHERE spot_id = ? AND hall_id = ? LIMIT 201',
                    preg_replace('/\s+/', ' ', trim($sql)),
                );
                self::assertSame([2, 3], $params);
                return $stmt;
            });
        }
        $this->configure($provider, $db, $configuredSpot);
    }

    private static function hallResponse(mixed $response): array
    {
        return ['spots.getSpotTablesHalls', ['spot_id' => 2], $response];
    }

    private static function tableResponse(mixed $response): array
    {
        return ['spots.getTableHallTables', ['spot_id' => 2, 'hall_id' => 3, 'without_deleted' => 1], $response];
    }

    private static function validHall(): array
    {
        return ['spot_id' => 2, 'hall_id' => 3, 'hall_name' => 'Garden'];
    }

    private static function validTable(): array
    {
        return ['spot_id' => 2, 'hall_id' => 3, 'table_id' => 7, 'table_title' => 'Seven'];
    }

    private function assertToolError(string $name, array $args, string $message): void
    {
        $result = $this->call($name, $args)['result'];
        self::assertTrue($result['isError']);
        self::assertStringContainsString($message, $result['content'][0]['text']);
        self::assertStringNotContainsString('private-fixture', $result['content'][0]['text']);
    }

    public function test_malformed_or_failed_hall_list_is_not_reported_as_empty(): void
    {
        $responses = [
            [null, 'Hall list is unavailable.'],
            [['response' => []], 'Hall list is unavailable.'],
            [[null, ['hall_id' => 3, 'hall_name' => 'Unproven']], 'no identifiable rows'],
            [[['spot_id' => 2, 'hall_id' => 3]], 'hall name is missing'],
            [new \RuntimeException('private-fixture'), 'Не получилось получить данные'],
        ];
        foreach ($responses as [$response, $message]) {
            $this->configureResponses([self::hallResponse($response)]);
            $this->assertToolError('reservation_halls', ['spot_id' => 2], $message);
        }
    }

    public function test_malformed_or_failed_table_list_is_not_reported_as_empty_or_read_from_db(): void
    {
        $responses = [
            [null, 'Table list is unavailable.'],
            [['response' => []], 'Table list is unavailable.'],
            [[null, ['table_id' => 7], ['hall_id' => 3, 'table_id' => 7, 'spot_id' => 'invalid']], 'no identifiable rows'],
            [new \RuntimeException('private-fixture'), 'Не получилось получить данные'],
        ];
        foreach ($responses as [$response, $message]) {
            $this->configureResponses([self::hallResponse([self::validHall()]), self::tableResponse($response)]);
            $this->assertToolError('reservation_tables', ['spot_id' => 2, 'hall_id' => 3], $message);
        }
    }

    public function test_empty_and_identifiable_foreign_or_deleted_rows_are_legitimate_empty_results(): void
    {
        foreach ([[], [['spot_id' => 9, 'hall_id' => 3], ['spot_id' => 2, 'hall_id' => 5, 'deleted' => 1]]] as $halls) {
            $this->configureResponses([self::hallResponse($halls)]);
            self::assertSame(['spot_id' => 2, 'halls' => []], $this->answer('reservation_halls', ['spot_id' => 2]));
        }
        foreach ([[], [
            ['spot_id' => 9, 'hall_id' => 3, 'table_id' => 7],
            ['hall_id' => 4, 'table_id' => 8],
            ['hall_id' => 3, 'table_id' => 9, 'delete' => 1],
        ]] as $tables) {
            $this->configureResponses([self::hallResponse([self::validHall()]), self::tableResponse($tables)]);
            self::assertSame(['spot_id' => 2, 'hall_id' => 3, 'tables' => []],
                $this->answer('reservation_tables', ['spot_id' => 2, 'hall_id' => 3]));
        }
    }

    public function test_hall_and_table_row_caps_fail_closed_without_partial_data(): void
    {
        $halls = array_fill(0, 101, self::validHall());
        $this->configureResponses([self::hallResponse($halls)]);
        $this->assertToolError('reservation_halls', ['spot_id' => 2], 'safe limit (100 rows)');
        $this->configureResponses([self::hallResponse($halls)]);
        $this->assertToolError('reservation_tables', ['spot_id' => 2, 'hall_id' => 3], 'safe limit (100 rows)');

        $tables = array_fill(0, 201, self::validTable());
        $this->configureResponses([self::hallResponse([self::validHall()]), self::tableResponse($tables)]);
        $this->assertToolError('reservation_tables', ['spot_id' => 2, 'hall_id' => 3], 'safe limit (200 rows)');
        $this->configureResponses([self::hallResponse([self::validHall()]), self::tableResponse([self::validTable()])],
            array_fill(0, 201, ['poster_table_id' => 7]));
        $this->assertToolError('reservation_tables', ['spot_id' => 2, 'hall_id' => 3], 'settings exceed the safe limit (200 rows)');
    }

    public function test_exact_row_and_unicode_label_limits_succeed(): void
    {
        $label = str_repeat('界', 80);
        $halls = array_map(static fn (int $id): array => ['spot_id' => 2, 'hall_id' => $id, 'hall_name' => $label], range(1, 100));
        $this->configureResponses([self::hallResponse($halls)]);
        $answer = $this->answer('reservation_halls', ['spot_id' => 2]);
        self::assertCount(100, $answer['halls']);
        self::assertSame($label, $answer['halls'][99]['hall_name']);

        $tables = array_map(static fn (int $id): array => ['hall_id' => 3, 'table_id' => $id, 'table_title' => $label], range(1, 200));
        $this->configureResponses([self::hallResponse([self::validHall()]), self::tableResponse($tables)], []);
        $answer = $this->answer('reservation_tables', ['spot_id' => 2, 'hall_id' => 3]);
        self::assertCount(200, $answer['tables']);
        self::assertSame($label, $answer['tables'][199]['label']);
    }

    public function test_overlong_or_invalid_labels_fail_closed_without_truncating(): void
    {
        foreach ([str_repeat('界', 81), str_repeat('a', 321), "\xff"] as $label) {
            $hall = array_replace(self::validHall(), ['hall_name' => $label]);
            $this->configureResponses([self::hallResponse([$hall])]);
            $this->assertToolError('reservation_halls', ['spot_id' => 2], 'invalid or longer than 80 characters');

            foreach (['table_title', 'table_num'] as $field) {
                $table = array_replace(self::validTable(), [$field => $label]);
                $this->configureResponses([self::hallResponse([self::validHall()]), self::tableResponse([$table])], []);
                $this->assertToolError('reservation_tables', ['spot_id' => 2, 'hall_id' => 3], 'invalid or longer than 80 characters');
            }
            $this->configureResponses([self::hallResponse([self::validHall()]), self::tableResponse([self::validTable()])],
                [['poster_table_id' => 7, 'display_name' => $label]]);
            $this->assertToolError('reservation_tables', ['spot_id' => 2, 'hall_id' => 3], 'invalid or longer than 80 characters');
        }
    }

    public function test_missing_or_invalid_spot_config_blocks_both_tools_before_reads(): void
    {
        foreach (['', '0', 'invalid', '2.5'] as $configuredSpot) {
            $this->configureResponses([], configuredSpot: $configuredSpot);
            $this->assertToolError('reservation_halls', ['spot_id' => 1], 'Spot not available.');
            $this->assertToolError('reservation_tables', ['spot_id' => 1, 'hall_id' => 3], 'Spot not available.');
        }
    }
}
