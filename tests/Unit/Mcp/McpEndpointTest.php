<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Contracts\ToolsetInterface;
use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Mcp\Http\McpController;
use App\Mcp\Services\McpServer;
use App\Mcp\Services\TokenAuthenticator;
use App\Mcp\Services\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require_once __DIR__ . '/Fakes.php';

/** /mcp: токен → сотрудник → его права, протокол и журнал. */
final class McpEndpointTest extends TestCase
{
    private FakeTokens $tokens;
    private FakeLog $log;
    /** @var array<string,mixed>|false строка сотрудника в базе */
    private array|false $user = ['is_active' => 1, 'permissions_json' => '{"payday":1}'];
    private string $token;
    private bool $dbDown = false;

    protected function setUp(): void
    {
        $this->tokens = new FakeTokens();
        $this->log    = new FakeLog();
        $this->token  = $this->tokens->issue('staff@example.com', 'ноутбук');
    }

    private function controller(): McpController
    {
        $this->tokens->permissionsOf = fn (): ?string => match (true) {
            $this->dbDown => throw new \PDOException('gone away'),
            is_array($this->user) && $this->user['is_active'] === 1 => $this->user['permissions_json'],
            default => null,
        };

        $set = new class implements ToolsetInterface {
            public function tools(): array
            {
                return [
                    new Tool('pay', 'Pay', 'd', ['payday'], Args::RANGE + [
                        'status' => ['type' => 'string', 'enum' => ['all', 'open']], 'search' => ['type' => 'string'], 'id' => ['type' => 'integer'],
                    ], static fn (Args $a) => $a->range()->asArray()),
                    new Tool('plan', 'Plan', 'd', ['schedule'], [], static fn () => ['ok' => 1]),
                    new Tool('broken', 'Broken', 'd', ['payday'], [], static fn () => throw new \RuntimeException('SQLSTATE secret')),
                ];
            }
        };
        return new McpController(
            new TokenAuthenticator($this->tokens),
            new McpServer(new ToolRegistry([$set]), $this->log, new NullLogger()),
            new NullLogger(),
            'https://veranda.my',
        );
    }

    private function send(mixed $body, ?string $token = null, string $method = 'POST', string $origin = ''): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/mcp')
            ->withHeader('Authorization', 'Bearer ' . ($token ?? $this->token));
        if ($origin !== '') $request = $request->withHeader('Origin', $origin);
        $request->getBody()->write(is_string($body) ? $body : (string) json_encode($body));
        return $this->controller()->handle($request, new Response());
    }

    private function rpc(string $method, array $params = []): array
    {
        $response = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
        self::assertSame(200, $response->getStatusCode());
        return json_decode((string) $response->getBody(), true);
    }

    private function toolNames(): array
    {
        return array_column($this->rpc('tools/list')['result']['tools'], 'name');
    }

    public function test_without_a_valid_token_nothing_works_and_the_client_learns_where_to_sign_in(): void
    {
        foreach (['', 'wrong', 'vrnd_mcp_999'] as $token) {
            $response = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $token);
            self::assertSame(401, $response->getStatusCode());
            self::assertStringContainsString('https://veranda.my/.well-known/oauth-protected-resource/mcp', $response->getHeaderLine('WWW-Authenticate'));
        }
        $this->tokens->revoke(1, 'admin@example.com');
        self::assertSame(401, $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->getStatusCode(), 'отозванный токен');
    }

    public function test_disabled_or_deleted_employee_loses_access_at_once(): void
    {
        self::assertSame(['pay', 'broken'], $this->toolNames());
        foreach ([['is_active' => 0, 'permissions_json' => '{"admin":1,"payday":1}'], false] as $user) {
            $this->user = $user;
            self::assertSame(401, $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->getStatusCode());
        }
    }

    public function test_changed_rights_change_the_tools_on_the_next_request(): void
    {
        self::assertSame(['pay', 'broken'], $this->toolNames());
        $this->user = ['is_active' => 1, 'permissions_json' => '{"schedule":1}'];
        self::assertSame(['plan'], $this->toolNames());

        $answer = $this->rpc('tools/call', ['name' => 'pay', 'arguments' => []]);
        self::assertSame(-32602, $answer['error']['code'], 'вызов по старому списку не проходит');
        self::assertSame([], $this->log->rows);
        self::assertFalse($this->rpc('tools/call', ['name' => 'plan'])['result']['isError']);
    }

    public function test_call_returns_data_and_is_logged(): void
    {
        $answer = $this->rpc('tools/call', ['name' => 'pay', 'arguments' => ['date_from' => '2026-12-01', 'date_to' => '2026-12-03']]);
        self::assertFalse($answer['result']['isError']);
        self::assertSame('{"from":"2026-12-01","to":"2026-12-03"}', $answer['result']['content'][0]['text']);
        self::assertSame([['staff@example.com', 1, 'pay', ['date_from' => '2026-12-01', 'date_to' => '2026-12-03'], true]], $this->log->rows);
        self::assertSame([1], $this->tokens->touched);
    }

    public function test_write_requires_audit_before_handler(): void
    {
        $counter = new class { public int $calls = 0; };
        $set = new class($counter) implements ToolsetInterface {
            public function __construct(private object $counter) {}
            public function tools(): array
            {
                return [new Tool('write', 'Write', 'd', ['payday'], [], function () {
                    $this->counter->calls++;
                    return ['ok' => true];
                }, readOnly: false)];
            }
        };
        $server = new McpServer(new ToolRegistry([$set]), $this->log, new NullLogger());
        $caller = new \App\Mcp\Domain\Caller('staff@example.com', 1, ['payday' => true], true);
        $call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'write']];
        $this->log->down = true;
        self::assertSame(-32603, $server->handle($call, $caller)['error']['code']);
        self::assertSame(0, $counter->calls);
        $this->log->down = false;
        self::assertFalse($server->handle($call, $caller)['result']['isError']);
        self::assertSame(1, $counter->calls);
        self::assertSame(['write:started', 'write'], array_column($this->log->rows, 2));
    }

    public function test_bad_arguments_are_explained_and_internal_errors_are_hidden(): void
    {
        foreach (['2026-02-30', 'вчера', '2026-12-1', 5] as $bad) {
            $answer = $this->rpc('tools/call', ['name' => 'pay', 'arguments' => ['date_from' => $bad]]);
            self::assertTrue($answer['result']['isError']);
            self::assertStringContainsString('date_from', $answer['result']['content'][0]['text']);
        }
        $answer = $this->rpc('tools/call', ['name' => 'pay', 'arguments' => ['date_from' => '2026-01-01', 'date_to' => '2026-12-01']]);
        self::assertStringContainsString('Слишком большой период', $answer['result']['content'][0]['text']);

        $answer = $this->rpc('tools/call', ['name' => 'broken']);
        self::assertTrue($answer['result']['isError']);
        self::assertStringNotContainsString('SQLSTATE', $answer['result']['content'][0]['text']);
    }

    public function test_protocol_basics(): void
    {
        self::assertSame('2025-06-18', $this->rpc('initialize', ['protocolVersion' => '2025-06-18'])['result']['protocolVersion']);
        self::assertSame('2025-11-25', $this->rpc('initialize', ['protocolVersion' => '2099-01-01'])['result']['protocolVersion']);
        self::assertSame(-32601, $this->rpc('nope')['error']['code']);
        self::assertStringContainsString('"result":{}', (string) $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->getBody());

        $note = $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        self::assertSame(202, $note->getStatusCode());
        self::assertSame('', (string) $note->getBody());

        self::assertSame(400, $this->send('{broken')->getStatusCode());
        self::assertSame(-32600, json_decode((string) $this->send('5')->getBody(), true)['error']['code']);
        self::assertSame(405, $this->send('', null, 'GET')->getStatusCode());

    }

    public function test_one_message_per_request_so_rights_are_checked_before_every_tool(): void
    {
        $call   = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'pay']];
        $answer = json_decode((string) $this->send([$call, $call])->getBody(), true);
        self::assertSame(-32600, $answer['error']['code']);
        self::assertSame([], $this->log->rows, 'из пачки не выполнен ни один вызов');
        self::assertSame(413, $this->send('"' . str_repeat('a', 70000) . '"')->getStatusCode());
    }

    public function test_foreign_page_is_refused_and_programs_without_origin_work(): void
    {
        $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
        foreach (['https://evil.example', 'null', 'http://veranda.my', 'https://veranda.my.evil.example'] as $origin) {
            self::assertSame(403, $this->send($ping, null, 'POST', $origin)->getStatusCode(), $origin);
        }
        self::assertSame([], $this->tokens->touched, 'до проверки токена дело не дошло');
        self::assertSame(200, $this->send($ping, null, 'POST', 'https://veranda.my')->getStatusCode());
        self::assertSame(200, $this->send($ping)->getStatusCode());
    }

    public function test_log_keeps_only_declared_arguments_and_without_it_no_data_is_given(): void
    {
        $args = ['date_from' => '2026-12-01', 'date_to' => '2026-12-01', 'password' => 'секрет'];
        $this->rpc('tools/call', ['name' => 'pay', 'arguments' => $args]);
        self::assertSame(['date_from' => '2026-12-01', 'date_to' => '2026-12-01'], $this->log->rows[0][3]);

        $this->rpc('tools/call', ['name' => 'pay', 'arguments' => [
            'status' => 'open', 'id' => 7, 'search' => 'Иван +84 900 vrnd_mcp_secret', 'date_from' => "2026-12-01\n",
        ]]);
        self::assertSame(['status' => 'open', 'id' => 7, 'search' => 'текст, знаков: 28', 'date_from' => 'текст, знаков: 11'], $this->log->rows[1][3]);
        $this->rpc('tools/call', ['name' => 'pay', 'arguments' => ['status' => 'секрет', 'id' => ['секрет']]]);
        $this->rpc('tools/call', ['name' => 'pay', 'arguments' => ['search' => 84900123456, 'id' => '84900123456']]);
        self::assertStringNotContainsString('84900123456', (string) json_encode($this->log->rows));
        self::assertStringNotContainsString('секрет', (string) json_encode($this->log->rows, JSON_UNESCAPED_UNICODE));

        $this->log->down = true;
        $answer = $this->rpc('tools/call', ['name' => 'pay', 'arguments' => $args]);
        self::assertTrue($answer['result']['isError']);
        self::assertStringNotContainsString('2026-12-01', $answer['result']['content'][0]['text']);
    }

    public function test_database_failure_is_temporary_not_a_lost_token(): void
    {
        $this->dbDown = true;
        $response = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        self::assertSame(503, $response->getStatusCode());
        self::assertStringNotContainsString('gone away', (string) $response->getBody());
    }
}
