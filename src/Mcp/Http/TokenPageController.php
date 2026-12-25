<?php

declare(strict_types=1);

namespace App\Mcp\Http;

use App\Infrastructure\SessionCsrf;
use App\Mcp\Contracts\TokenRepositoryInterface;
use App\Mcp\Domain\Caller;
use App\Mcp\Services\ToolRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /admin/mcp — подключение Claude. Каждый сотрудник видит и отзывает свои
 * токены, администратор — все. Отдельного права нет: инструменты и так
 * ограничены правами сотрудника.
 */
final class TokenPageController
{
    private const CSRF_KEY = 'mcp_tokens_csrf';

    public function __construct(
        private readonly TokenRepositoryInterface $tokens,
        private readonly ToolRegistry             $tools,
        private readonly string                   $baseUrl,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $email   = (string) $request->getAttribute('user_email', '');
        $caller  = new Caller($email, 0, (array) ($_SESSION['user_permissions'] ?? []), true);
        $isAdmin = $caller->canAny('admin');
        $flashOk = $flashErr = '';
        $newToken = null;

        if ($request->getMethod() === 'POST') {
            $body = (array) $request->getParsedBody();
            $csrf = $body['csrf'] ?? '';
            if (!is_string($csrf) || !SessionCsrf::verify(self::CSRF_KEY, $csrf)) {
                $response->getBody()->write('Forbidden: устаревшая форма — обновите страницу и повторите.');
                return $response->withStatus(403)->withHeader('Content-Type', 'text/plain; charset=utf-8');
            }
            if (isset($body['create'])) {
                $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
                $newToken = $this->tokens->issue($email, $name !== '' ? $name : 'Claude Code');
                if ($newToken === null) $flashErr = 'Токен не создан: ваш доступ отключён.';
            } elseif (isset($body['write_token'])) {
                $enabled = ($body['write_enabled'] ?? null) === '1';
                $done = $this->tokens->setWrite((int) $body['write_token'], $email, $enabled);
                $done ? $flashOk = 'Режим подключения изменён.' : $flashErr = 'Подключение не изменено.';
            } elseif (isset($body['revoke'])) {
                $done = $this->tokens->revoke((int) $body['revoke'], $email, $isAdmin ? null : $email);
                $done ? $flashOk = 'Токен отозван.' : $flashErr = 'Такого действующего токена нет.';
            }
        }

        $tokens      = $this->tokens->listActive($isAdmin ? null : $email);
        $tools       = $this->tools->availableTo($caller);
        $csrfToken   = SessionCsrf::token(self::CSRF_KEY);
        $endpoint    = $this->baseUrl . '/mcp';
        $pageTitle   = 'Подключение Claude';
        $currentPath = '/admin/mcp';

        ob_start();
        require __DIR__ . '/../../Views/mcp/tokens.php';
        $content = (string) ob_get_clean();
        ob_start();
        require __DIR__ . '/../../Views/layout.php';
        $response->getBody()->write((string) ob_get_clean());
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8')->withHeader('Cache-Control', 'no-store');
    }
}
