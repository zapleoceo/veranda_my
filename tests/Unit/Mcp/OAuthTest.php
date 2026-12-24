<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Http\OAuthController;
use App\Mcp\Services\ClientId;
use App\Mcp\Services\RedirectUris;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require_once __DIR__ . '/Fakes.php';

/** Вход Claude в браузере: регистрация → согласие сотрудника → код → личный токен. */
final class OAuthTest extends TestCase
{
    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private FakeTokens $tokens;
    private OAuthController $oauth;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->tokens = new FakeTokens();
        $this->oauth  = new OAuthController(new FakeOAuth(), $this->tokens, 'https://veranda.my');
    }

    protected function tearDown(): void { $_SESSION = []; }

    private function call(string $action, string $method, array $data): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/x')->withAttribute('user_email', 'staff@example.com');
        $request = $method === 'GET' ? $request->withQueryParams($data) : $request->withParsedBody($data);
        return $this->oauth->{$action}($request, new Response());
    }

    private function json(ResponseInterface $r): array { return json_decode((string) $r->getBody(), true); }

    private function ask(array $change = []): array
    {
        $client = $this->json($this->call('register', 'POST', ['client_name' => 'Claude <b>', 'redirect_uris' => [self::CALLBACK]]));
        return $change + [
            'client_id' => $client['client_id'], 'redirect_uri' => self::CALLBACK, 'response_type' => 'code',
            'code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'state' => 'st&1',
            'resource' => 'https://veranda.my/mcp',
        ];
    }

    /** @return array{0:array,1:string} параметры запроса и код */
    private function approve(): array
    {
        $ask  = $this->ask();
        $page = $this->call('authorize', 'GET', $ask);
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        foreach (['staff@example.com', 'claude.ai', 'Claude &lt;b&gt;'] as $shown) self::assertStringContainsString($shown, $html);
        self::assertSame('DENY', $page->getHeaderLine('X-Frame-Options'));

        $back = $this->call('authorize', 'POST', $ask + ['csrf' => $_SESSION['mcp_oauth_csrf'], 'decision' => 'allow']);
        self::assertSame(302, $back->getStatusCode());
        self::assertStringStartsWith(self::CALLBACK . '?', $back->getHeaderLine('Location'));
        parse_str((string) parse_url($back->getHeaderLine('Location'), PHP_URL_QUERY), $q);
        self::assertSame('st&1', $q['state']);
        self::assertSame('https://veranda.my', $q['iss']);
        return [$ask, $q['code']];
    }

    private function exchange(array $ask, string $code, array $change = []): ResponseInterface
    {
        return $this->call('token', 'POST', $change + [
            'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $ask['client_id'],
            'redirect_uri' => self::CALLBACK, 'code_verifier' => self::VERIFIER,
        ]);
    }

    public function test_full_sign_in_gives_a_personal_token_once(): void
    {
        [$ask, $code] = $this->approve();
        $token = $this->json($this->exchange($ask, $code));
        self::assertSame('Bearer', $token['token_type']);
        self::assertSame('staff@example.com', $this->tokens->find($token['access_token'])['user_email']);
        self::assertSame('invalid_grant', $this->json($this->exchange($ask, $code))['error'], 'код одноразовый');
        self::assertCount(1, $this->tokens->rows);
    }

    public function test_code_is_bound_to_client_address_and_verifier(): void
    {
        foreach ([['code_verifier' => 'other'], ['client_id' => 'client9'], ['resource' => 'https://other.example/mcp'], ['redirect_uri' => 'https://claude.ai/other']] as $change) {
            [$ask, $code] = $this->approve();
            self::assertSame(400, $this->exchange($ask, $code, $change)->getStatusCode());
        }
        [$ask, $code] = $this->approve();
        $this->tokens->users['staff@example.com'] = 2;
        self::assertSame(400, $this->exchange($ask, $code)->getStatusCode(), 'сотрудника удалили и завели заново');
        self::assertSame([], $this->tokens->rows);
    }

    public function test_foreign_return_address_never_gets_a_redirect(): void
    {
        foreach ([['redirect_uri' => 'https://evil.example/cb'], ['client_id' => 'unknown']] as $change) {
            $response = $this->call('authorize', 'GET', $this->ask($change));
            self::assertSame(400, $response->getStatusCode());
            self::assertSame('', $response->getHeaderLine('Location'));
        }
    }

    public function test_refusal_missing_pkce_and_stale_form(): void
    {
        $ask  = $this->ask();
        $this->call('authorize', 'GET', $ask);
        $deny = $this->call('authorize', 'POST', $ask + ['csrf' => $_SESSION['mcp_oauth_csrf'], 'decision' => 'deny']);
        self::assertStringContainsString('error=access_denied', $deny->getHeaderLine('Location'));
        self::assertSame(403, $this->call('authorize', 'POST', $ask + ['csrf' => 'bad', 'decision' => 'allow'])->getStatusCode());
        foreach (['code_challenge' => '', 'code_challenge_method' => 'plain'] as $key => $value) {
            $r = $this->call('authorize', 'GET', $this->ask([$key => $value]));
            self::assertStringContainsString('error=invalid_request', $r->getHeaderLine('Location'));
        }
    }

    public function test_return_addresses(): void
    {
        foreach ([self::CALLBACK, 'http://localhost:3118/callback', 'http://127.0.0.1/cb'] as $ok) self::assertTrue(RedirectUris::acceptable($ok), $ok);
        foreach (['http://claude.ai/api/mcp/auth_callback', 'https://claude.ai/other', 'https://evil.example/cb', 'https://localhost.evil.example/cb', 'javascript:alert(1)', 'https://a@evil.example/', "https://a.b/\r\nX: 1", 'https://a.b/#x', '//a.b', ''] as $bad) {
            self::assertFalse(RedirectUris::acceptable($bad), $bad);
            self::assertSame(400, $this->call('register', 'POST', ['redirect_uris' => [$bad]])->getStatusCode());
        }
        self::assertTrue(RedirectUris::matches('http://localhost:5000/callback', ['http://localhost:3118/callback']), 'порт локальной программы любой');
        self::assertFalse(RedirectUris::matches('http://localhost:5000/other', ['http://localhost:3118/callback']));
    }

    public function test_client_id_made_by_hand_is_not_accepted(): void
    {
        self::assertSame(['name' => 'Claude', 'redirect_uris' => [self::CALLBACK]], ClientId::read(ClientId::make('Claude', [self::CALLBACK])));
        foreach (['', '%%%', ClientId::make('Claude', ['https://evil.example/cb']), ClientId::make("a\nb", [self::CALLBACK]), ClientId::make('Claude', [])] as $bad) {
            self::assertNull(ClientId::read($bad));
        }
    }
}
