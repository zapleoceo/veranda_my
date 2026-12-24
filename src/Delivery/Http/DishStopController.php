<?php
declare(strict_types=1);
namespace App\Delivery\Http;

use App\Delivery\Infrastructure\OrderAppConfig;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * /delivery-manager — the stop list moved into the Telegram Mini App
 * (screen «Стоп-лист», /order/api/stops). Old bookmarks and links land
 * there: t.me/<bot>?startapp=stoplist opens it straight away.
 */
final class DishStopController
{
    public function __construct(private readonly OrderAppConfig $config) {}

    public function page(Request $req, Response $res): Response
    {
        return $res->withStatus(302)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Location', self::link($this->config->botUsername()));
    }

    public static function link(string $bot): string
    {
        return 'https://t.me/' . rawurlencode($bot) . '?startapp=stoplist';
    }
}
