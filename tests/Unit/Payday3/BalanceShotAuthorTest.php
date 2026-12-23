<?php

declare(strict_types=1);

namespace Tests\Unit\Payday3;

use App\Infrastructure\Database;
use App\Payday3\Contracts\TelegramNotifierInterface;
use App\Payday3\Http\Actions\BalanceScreenshotAction;
use App\Payday3\Http\Actions\BalanceShotsAction;
use App\Payday3\Repositories\BalanceShotAuthors;
use App\Payday3\Services\BalanceShotStore;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use DI\Container;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use App\Middleware\AuthMiddleware;
use App\Services\UserPermissionsService;

final class BalanceShotAuthorTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/lV0AAAAASUVORK5CYII=';

    public function testCaptureThenArchiveFromRealActions(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('SQLite unavailable.');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE audit (id INTEGER PRIMARY KEY, user_email TEXT, action TEXT, payload_json TEXT, fingerprint TEXT)');
        $pdo->exec('CREATE TABLE users (email TEXT, is_active INTEGER, permissions_json TEXT)');
        $pdo->exec("INSERT INTO users VALUES ('secret@example.test', 1, '{}')");
        $db = $this->createMock(Database::class);
        $db->method('t')->willReturnMap([['payday_audit_log', 'audit'], ['users', 'users']]);
        $db->method('query')->willReturnCallback(static function ($sql, $params = []) use ($pdo) {
            // SQLite fixture already supplies the production table columns and exercises the actual read/write SQL.
            if (str_starts_with($sql, 'CREATE TABLE IF NOT EXISTS')) return $pdo->query('SELECT 1');
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        });
        $authors = new BalanceShotAuthors(fn() => $db);
        $dir = sys_get_temp_dir() . '/payday-authors-' . bin2hex(random_bytes(8));
        $store = new BalanceShotStore($dir);
        $oldSession = $_SESSION ?? null;
        try {
            $old = $store->save(base64_decode(self::PNG), 'image/png')['name'];
            $store->markDailySent('20261205', $old);
            $notifier = $this->createMock(TelegramNotifierInterface::class);
            $notifier->expects(self::exactly(3))->method('sendPhoto')
                ->with(base64_decode(self::PNG), 'image/png', 'Итоговый баланс')->willReturn(['ok' => true]);
            $capture = new BalanceScreenshotAction($notifier, store: $store, authors: $authors);
            $container = new Container();
            $container->set(AuthMiddleware::class, new AuthMiddleware(new ResponseFactory(), new UserPermissionsService($db)));
            $container->set(BalanceScreenshotAction::class, $capture);
            $container->set(BalanceShotsAction::class, new BalanceShotsAction($store, $authors));
            $app = AppFactory::create(container: $container);
            require dirname(__DIR__, 3) . '/src/Bootstrap/routes.php';
            $factory = new ServerRequestFactory();
            $post = $factory->createServerRequest('POST', 'https://veranda.test/payday3/api/balances/telegram')
                ->withHeader('Origin', 'https://veranda.test')->withHeader('X-CSRF-Token', str_repeat('a', 64))
                ->withParsedBody(['image' => 'data:image/png;base64,' . self::PNG, 'author' => 'Подмена']);
            $get = $factory->createServerRequest('GET', '/payday3/api/balances/shots')->withHeader('Accept', 'application/json');
            $_SESSION = [];
            self::assertSame(401, $app->handle($get)->getStatusCode());
            $_SESSION = ['user_name' => 'Анна Тестовая', 'user_email' => 'secret@example.test',
                'payday3_csrf' => str_repeat('a', 64)];
            self::assertSame(403, $app->handle($get)->getStatusCode());
            $pdo->exec("UPDATE users SET permissions_json = '{\"payday\":1}'");
            self::assertSame(403, $app->handle($post->withoutHeader('X-CSRF-Token'))->getStatusCode());
            self::assertSame(200, $app->handle($post)->getStatusCode());
            $byAnna = $store->latest()['name'];
            $_SESSION['user_name'] = 'secret@example.test'; // Auth callback falls back to email when there is no name.
            self::assertSame(200, $app->handle($post)->getStatusCode());
            $unknown = $store->latest()['name'];
            $down = new BalanceShotAuthors(static fn() => throw new \RuntimeException('simulated outage'));
            $_SESSION['user_name'] = 'После сбоя';
            self::assertSame(200, (new BalanceScreenshotAction($notifier, store: $store, authors: $down))($post, new Response())->getStatusCode());
            $raw = (string)$app->handle($get)->getBody();
            $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['data'];
            $items = array_column($data['items'], null, 'name');
            self::assertCount(4, $items);
            self::assertSame('Анна Тестовая', $items[$byAnna]['author']);
            self::assertNull($items[$unknown]['author']);
            self::assertNull($items[$old]['author']);
            self::assertTrue($items[$old]['daily_sent']);
            self::assertStringNotContainsString('secret@', $raw);
            self::assertStringNotContainsString('Подмена', $raw);
            self::assertSame(base64_decode(self::PNG), $store->read($old));
            self::assertCount(4, glob($dir . '/*.png'));
            self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM audit')->fetchColumn());
            self::assertSame('', $pdo->query('SELECT user_email FROM audit')->fetchColumn());
            $degraded = json_decode((string)(new BalanceShotsAction($store, $down))($get, new Response())->getBody(), true);
            self::assertCount(4, $degraded['data']['items']);
            self::assertSame([null, null, null, null], array_column($degraded['data']['items'], 'author'));
        } finally {
            if ($oldSession === null) unset($_SESSION); else $_SESSION = $oldSession;
            foreach (array_diff(scandir($dir), ['.', '..']) as $file) unlink($dir . '/' . $file);
            rmdir($dir);
        }
    }
}
