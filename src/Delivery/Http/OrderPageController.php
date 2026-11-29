<?php

declare(strict_types=1);

namespace App\Delivery\Http;

use App\Delivery\Infrastructure\OrderAppConfig;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /order — the Mini App shell. Everything else is loaded by the
 * page through /order/api with the Telegram signature.
 *
 * Telegram Web (web.telegram.org) runs Mini Apps in an iframe, so framing
 * is allowed for Telegram and nobody else.
 */
final class OrderPageController
{
    public function __construct(private readonly OrderAppConfig $config) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $root = __DIR__ . '/../../../order/assets';
        $version = static fn(string $rel) => self::fingerprint($root . '/' . $rel);
        $importMap = self::importMap($root);
        $settings = $this->config->frontend();

        ob_start();
        require __DIR__ . '/../../Views/order/app.php';
        $response->getBody()->write((string)ob_get_clean());

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Content-Security-Policy', "frame-ancestors 'self' https://web.telegram.org https://*.telegram.org")
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Cache-Control', 'no-cache');
    }

    /** Content hash: changes exactly when the file does, whatever the deploy does to mtimes. */
    private static function fingerprint(string $path): string
    {
        return is_file($path) ? substr((string)hash_file('crc32b', $path), 0, 8) : '1';
    }

    /**
     * Every ES module with its fingerprint. app.js imports ./core/*.js and
     * ./views/*.js by plain paths, and Cloudflare keeps .js for 4 hours: without
     * this map a fresh app.js could run against last deploy's modules.
     *
     * @return array<string, string> URL path => versioned URL
     */
    public static function importMap(string $root): array
    {
        $map = [];
        $dir = $root . '/js';
        if (!is_dir($dir)) return $map;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || $f->getExtension() !== 'js') continue;
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
            $url = '/order/assets/js/' . $rel;
            $map[$url] = $url . '?v=' . self::fingerprint($f->getPathname());
        }
        ksort($map);
        return $map;
    }
}
