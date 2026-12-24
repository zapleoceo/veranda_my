<?php

declare(strict_types=1);

namespace App\Mcp\Http;

use App\Mcp\Services\McpServer;
use App\Mcp\Services\TokenAuthenticator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * POST /mcp — Streamable HTTP без состояния. Сессию сайта не открывает и её
 * cookie не принимает: доступ только по токену из заголовка.
 */
final class McpController
{
    /** Самый длинный настоящий запрос — сотни байт. */
    private const MAX_BODY = 65536;

    public function __construct(
        private readonly TokenAuthenticator $auth,
        private readonly McpServer          $server,
        private readonly LoggerInterface    $logger,
        private readonly string             $baseUrl,
    ) {}

    public function handle(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        // Чужая страница в браузере сотрудника сюда обращаться не должна. Claude и
        // Claude Code заголовок Origin не присылают.
        $origin = $request->getHeaderLine('Origin');
        if ($origin !== '' && $origin !== $this->baseUrl) {
            return Json::write($response, McpServer::error(null, -32600, 'Origin not allowed'), 403);
        }

        // Apache перекладывает заголовок в REDIRECT_* после внутреннего rewrite.
        $header = $request->getHeaderLine('Authorization')
            ?: (string) ($request->getServerParams()['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        try {
            $caller = $this->auth->authenticate($header);
        } catch (\Throwable $e) {
            $this->logger->error('mcp.auth_unavailable', ['error' => $e::class]);
            return Json::write($response, ['error' => 'База данных временно не отвечает. Повторите через минуту.'], 503)
                ->withHeader('Retry-After', '30');
        }
        if ($caller === null) {
            return Json::write($response, ['error' => 'invalid_token'], 401)->withHeader('WWW-Authenticate',
                'Bearer resource_metadata="' . $this->baseUrl . '/.well-known/oauth-protected-resource/mcp"');
        }

        // Поток событий сервер не ведёт, отдельной сессии для удаления нет.
        if ($request->getMethod() !== 'POST') {
            return $response->withStatus(405)->withHeader('Allow', 'POST');
        }

        $body = $request->getBody();
        if ($body->isSeekable()) $body->rewind();
        $json = '';
        while (!$body->eof() && strlen($json) <= self::MAX_BODY) $json .= $body->read(8192);
        if (strlen($json) > self::MAX_BODY) {
            return Json::write($response, McpServer::error(null, -32600, 'Request too large'), 413);
        }
        $message = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return Json::write($response, McpServer::error(null, -32700, 'Parse error'), 400);
        }

        // Одно сообщение на запрос: с версии 2025-06-18 пачек в протоколе нет.
        // Поэтому токен и права проверяются заново перед каждым инструментом.
        $answer = $this->server->handle($message, $caller);
        return $answer === null ? $response->withStatus(202) : Json::write($response, $answer);
    }
}
