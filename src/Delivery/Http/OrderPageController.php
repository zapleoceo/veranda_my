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
    public function __construct(
        private readonly OrderAppConfig $config,
        private readonly ?\App\Delivery\Services\GuestPaymentService $payments = null,
    ) {}

    /**
     * GET /order/qr.png?am=30000&tn=VR1006 — the VietQR code for our account
     * as PNG: shown in the Mini App, sent by the bot, saved to the gallery
     * (?dl=1) for «scan from photo» in any banking app.
     */
    public function qr(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $q = $request->getQueryParams();
        $tn = (string)($q['tn'] ?? '');
        $png = $this->payments?->qrPng((int)($q['am'] ?? 0), $tn);
        if ($png === null) {
            return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
        $response->getBody()->write($png);
        $r = $response
            ->withHeader('Content-Type', 'image/png')
            ->withHeader('Cache-Control', 'public, max-age=86400')
            // Telegram's downloadFile fetches it from the Mini App's origin.
            ->withHeader('Access-Control-Allow-Origin', '*');
        return ($q['dl'] ?? '') === '1'
            ? $r->withHeader('Content-Disposition', 'attachment; filename="veranda-' . preg_replace('/\W+/', '', $tn) . '.png"')
            : $r;
    }

    /**
     * GET /order/bank?app=bidv&am=30000&tn=VR1006 — opened from the pay
     * screen in the phone's browser (a Mini App can only open https). It
     * hands the transfer to that banking app at once; a big button repeats
     * it when the browser wants a tap. Only our own account is ever used.
     */
    public function bank(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $q = $request->getQueryParams();
        $app = (string)($q['app'] ?? '');
        $amount = (int)($q['am'] ?? 0);
        $ref = (string)($q['tn'] ?? '');
        $step = ($q['step'] ?? '') === 'manual' ? 'manual' : 'pay';
        $self = '/order/bank?' . http_build_query(['app' => $app, 'am' => $amount, 'tn' => $ref], '', '&', PHP_QUERY_RFC3986);
        $uri = $request->getUri();
        $origin = 'https://' . $uri->getHost() . ($uri->getPort() && !in_array($uri->getPort(), [80, 443], true) ? ':' . $uri->getPort() : '');
        $h = $this->payments?->handoff($app, $amount, $ref, $origin . $self, $step);
        $bot = $this->config->botUsername();

        ob_start();
        require __DIR__ . '/../../Views/order/bank.php';
        $response->getBody()->write((string)ob_get_clean());
        return $response
            ->withStatus($h === null ? 404 : 200)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store');
    }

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
