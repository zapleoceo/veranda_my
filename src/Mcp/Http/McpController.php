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
    public function __construct(
        private readonly TokenAuthenticator $auth,
        private readonly McpServer          $server,
        private readonly LoggerInterface    $logger,
        private readonly string             $baseUrl,
    ) {}

    public function handle(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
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

        $message = json_decode((string) $request->getBody(), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return Json::write($response, McpServer::error(null, -32700, 'Parse error'), 400);
        }

        // Пачка сообщений — для клиентов с протоколом 2025-03-26 и старше.
        $batch   = is_array($message) && $message !== [] && array_is_list($message);
        $answers = [];
        foreach ($batch ? $message : [$message] as $one) {
            $answer = $this->server->handle($one, $caller);
            if ($answer !== null) $answers[] = $answer;
        }
        if ($answers === []) return $response->withStatus(202);
        return Json::write($response, $batch ? $answers : $answers[0]);
    }
}
