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
        $version = static fn(string $rel) => (string)(@filemtime($root . '/' . $rel) ?: '1');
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
}
