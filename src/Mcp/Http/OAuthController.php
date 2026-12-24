<?php

declare(strict_types=1);

namespace App\Mcp\Http;

use App\Infrastructure\SessionCsrf;
use App\Mcp\Contracts\OAuthRepositoryInterface;
use App\Mcp\Contracts\TokenRepositoryInterface;
use App\Mcp\Services\ClientId;
use App\Mcp\Services\RedirectUris;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Вход для программ, где токен вставить некуда (Claude в браузере и на
 * телефоне): OAuth 2.1, код + PKCE S256, публичные клиенты.
 *
 * Сотрудник входит на сайт как обычно (Google) и подтверждает подключение.
 * Итог — такой же личный токен, что и созданный вручную: он виден на
 * /admin/mcp и там же отзывается. Поэтому срока и refresh-токена у него нет.
 */
final class OAuthController
{
    private const CSRF_KEY = 'mcp_oauth_csrf';

    public function __construct(
        private readonly OAuthRepositoryInterface $oauth,
        private readonly TokenRepositoryInterface $tokens,
        private readonly string                   $baseUrl,
    ) {}

    /** GET /.well-known/oauth-protected-resource[/mcp] */
    public function resource(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return Json::write($response, [
            'resource'                 => $this->baseUrl . '/mcp',
            'resource_name'            => 'Veranda',
            'authorization_servers'    => [$this->baseUrl],
            'bearer_methods_supported' => ['header'],
            'scopes_supported'         => ['mcp'],
        ]);
    }

    /** GET /.well-known/oauth-authorization-server */
    public function server(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return Json::write($response, [
            'issuer'                                => $this->baseUrl,
            'authorization_endpoint'                => $this->baseUrl . '/mcp/oauth/authorize',
            'token_endpoint'                        => $this->baseUrl . '/mcp/oauth/token',
            'registration_endpoint'                 => $this->baseUrl . '/mcp/oauth/register',
            'response_types_supported'              => ['code'],
            'grant_types_supported'                 => ['authorization_code'],
            'code_challenge_methods_supported'      => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported'                      => ['mcp'],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    /** POST /mcp/oauth/register — программа сообщает имя и адрес возврата. Прав это не даёт. */
    public function register(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $uris = $body['redirect_uris'] ?? null;
        if (!ClientId::validUris($uris)) {
            return Json::write($response, ['error' => 'invalid_redirect_uri'], 400);
        }
        $name = ClientId::cleanName($body['client_name'] ?? null);

        return Json::write($response, [
            'client_id'                  => ClientId::make($name, $uris),
            'client_name'                => $name,
            'redirect_uris'              => $uris,
            'grant_types'                => ['authorization_code'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], 201);
    }

    /** GET|POST /mcp/oauth/authorize — за AuthMiddleware: показывает запрос и принимает решение сотрудника. */
    public function authorize(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $post = $request->getMethod() === 'POST';
        $in   = $post ? (array) $request->getParsedBody() : $request->getQueryParams();
        $get  = static fn (string $k): string => is_string($in[$k] ?? null) ? $in[$k] : '';

        // Пока адрес возврата не проверен, отправлять туда нельзя даже ошибку.
        $client = ClientId::read($get('client_id'));
        $uri    = $get('redirect_uri');
        if ($client === null || !RedirectUris::matches($uri, $client['redirect_uris'])) {
            return $this->page($response, ['error' => 'Программа не зарегистрирована или прислала другой адрес возврата. Подключите её заново.'], 400);
        }
        if ($get('response_type') !== 'code' || $get('code_challenge_method') !== 'S256'
            || !preg_match('/\A[A-Za-z0-9_-]{43}\z/', $get('code_challenge'))) {
            return $this->back($response, $uri, ['error' => 'invalid_request', 'state' => $get('state')]);
        }
        if (!$this->isOurs($get('resource'))) {
            return $this->back($response, $uri, ['error' => 'invalid_target', 'state' => $get('state')]);
        }

        $email = (string) $request->getAttribute('user_email', '');
        if (!$post) {
            return $this->page($response, [
                'client' => $client['name'],
                'host'   => (string) parse_url($uri, PHP_URL_HOST),
                'email'  => $email,
                'fields' => ['csrf' => SessionCsrf::token(self::CSRF_KEY)] + array_combine(
                    $keys = ['client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'resource'],
                    array_map($get, $keys),
                ),
            ]);
        }
        if (!SessionCsrf::verify(self::CSRF_KEY, $get('csrf'))) {
            return $this->page($response, ['error' => 'Страница устарела. Начните подключение заново.'], 403);
        }
        if ($get('decision') !== 'allow') {
            return $this->back($response, $uri, ['error' => 'access_denied', 'state' => $get('state')]);
        }
        $code = $this->oauth->issueCode($get('client_id'), $uri, $get('code_challenge'), $email);
        return $this->back($response, $uri, ($code === null ? ['error' => 'access_denied'] : ['code' => $code]) + ['state' => $get('state')]);
    }

    /** POST /mcp/oauth/token — код меняется на личный токен. */
    public function token(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $in  = (array) $request->getParsedBody();
        $get = static fn (string $k): string => is_string($in[$k] ?? null) ? $in[$k] : '';
        if ($get('grant_type') !== 'authorization_code') {
            return Json::write($response, ['error' => 'unsupported_grant_type'], 400);
        }

        $code      = $this->oauth->consumeCode($get('code'));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $get('code_verifier'), true)), '+/', '-_'), '=');
        if ($code === null
            || !hash_equals($code['client_hash'], hash('sha256', $get('client_id')))
            || !hash_equals($code['redirect_uri'], $get('redirect_uri'))
            || !hash_equals($code['code_challenge'], $challenge)
            || !$this->isOurs($get('resource'))) {
            return Json::write($response, ['error' => 'invalid_grant'], 400);
        }

        // Выпуск сверяет запись сотрудника: удалённый, отключённый или заведённый заново токена не получит.
        $token = $this->tokens->issue($code['user_email'], ClientId::read($get('client_id'))['name'] ?? 'OAuth', $code['user_id']);
        if ($token === null) return Json::write($response, ['error' => 'invalid_grant'], 400);
        return Json::write($response, [
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'scope'        => 'mcp',
        ]);
    }

    /** Токен просят для нашего /mcp; старые клиенты параметр resource не присылают. */
    private function isOurs(string $resource): bool
    {
        return in_array(rtrim($resource, '/'), ['', $this->baseUrl . '/mcp'], true);
    }

    /** @param array<string,string> $params */
    private function back(ResponseInterface $response, string $uri, array $params): ResponseInterface
    {
        $query = http_build_query(array_filter($params + ['iss' => $this->baseUrl], static fn (string $v): bool => $v !== ''));
        return $response->withStatus(302)
            ->withHeader('Location', $uri . (str_contains($uri, '?') ? '&' : '?') . $query)
            ->withHeader('Cache-Control', 'no-store');
    }

    /** @param array{error?:string,client?:string,host?:string,email?:string,fields?:array<string,string>} $view */
    private function page(ResponseInterface $response, array $view, int $status = 200): ResponseInterface
    {
        ob_start();
        require __DIR__ . '/../../Views/mcp/authorize.php';
        $response->getBody()->write((string) ob_get_clean());
        return $response->withStatus($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }
}
