<?php
declare(strict_types=1);
namespace App\Delivery\Http;

use App\Delivery\Services\DishStopService;
use App\Delivery\Services\GuestMenuService;
use App\Delivery\Infrastructure\OrderAppConfig;
use App\Order\Infrastructure\Csrf;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DishStopController
{
    public function __construct(private readonly DishStopService $stops, private readonly GuestMenuService $menu, private readonly OrderAppConfig $config) {}

    public function page(Request $req, Response $res): Response
    {
        $res = $res->withHeader('Cache-Control','private, no-store')->withHeader('Content-Type','text/html; charset=utf-8');
        if (!$this->stops->canBrowser((string)$req->getAttribute('user_email',''))) return $res->withStatus(403);
        $items = $this->menu->catalog();
        uasort($items, static fn($a,$b) => strnatcasecmp($a->name,$b->name));
        $history = $this->stops->history();
        $token = Csrf::token();
        $key = bin2hex(random_bytes(16));
        $tg = 'https://t.me/'.rawurlencode($this->config->botUsername()).'?startapp';
        ob_start();
        try { require __DIR__.'/views/delivery-manager.php'; $html=(string)ob_get_contents(); }
        finally { ob_end_clean(); }
        $res->getBody()->write($html);
        return $res;
    }

    public function save(Request $req, Response $res): Response
    {
        $actor = (string)$req->getAttribute('user_email','');
        $res = $res->withHeader('Cache-Control','private, no-store')->withHeader('Content-Type','application/json; charset=utf-8');
        if (!$this->stops->canBrowser($actor)) return $res->withStatus(403);
        $body = (array)$req->getParsedBody();
        try {
            $mode = (string)($body['scope'] ?? '');
            $minutes = (int)($body['duration'] ?? 0);
            $reason = DishStopService::validate($mode, $minutes, (string)($body['reason'] ?? ''));
            $id = (int)($body['dish_id'] ?? 0);
            $item = $this->menu->liveCatalog()[$id] ?? null;
            if (!$item) throw new \InvalidArgumentException('Блюдо уже недоступно. Обновите список.');
            $this->stops->add($id,$item->name,$actor,$mode,$minutes,$reason,(string)($body['key'] ?? ''));
        } catch (\InvalidArgumentException $e) {
            $res->getBody()->write((string)json_encode(['error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE));
            return $res->withStatus(422);
        }
        $res->getBody()->write('{"ok":true}');
        return $res;
    }
}
