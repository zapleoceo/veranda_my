<?php

declare(strict_types=1);

namespace App\Delivery\Http;

use App\Delivery\Domain\OrderAppError;
use App\Delivery\Services\DishStopService;
use App\Delivery\Services\GuestMenuService;
use App\Infrastructure\Logger;
use App\Order\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * /order/api/stops — the staff stop list inside the Mini App.
 * Only Telegram accounts linked to a user with the right in /admin/access
 * (see DishStopService::allowed); everyone else gets «forbidden» and no data.
 * Refusals carry a plain Russian «message» for the manager.
 */
final class StopListController
{
    public function __construct(
        private readonly DishStopService  $stops,
        private readonly GuestMenuService $menu,
    ) {}

    /** GET — what is stopped now and the recent log. */
    public function index(Request $request, ResponseInterface $response): ResponseInterface
    {
        return $this->guarded($request, $response, function (): array {
            $now = time();
            $active = $log = [];
            foreach ($this->stops->history() as $r) {
                $row = self::row($r);
                if ((int)$r['until_ts'] > $now) $active[] = $row;
                elseif (count($log) < 30) $log[] = $row;
            }
            return ['pos' => $this->stops->posConnected(), 'active' => $active, 'log' => $log];
        });
    }

    /** POST {dish_id, mode, minutes, reason, key} */
    public function create(Request $request, ResponseInterface $response): ResponseInterface
    {
        return $this->guarded($request, $response, function (string $actor) use ($request): array {
            $b = Api::body($request);
            $id = (int)($b['dish_id'] ?? 0);
            $item = $this->menu->liveCatalog()[$id] ?? null;
            if ($item === null) throw new \InvalidArgumentException('Этого блюда уже нет в меню Poster. Обновите экран.');
            $this->stops->add($id, $item->name, $actor, (string)($b['mode'] ?? ''), (int)($b['minutes'] ?? 0),
                (string)($b['reason'] ?? ''), (string)($b['key'] ?? ''));
            return [];
        });
    }

    /** POST /stops/{id}/end — «Снять». */
    public function end(Request $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->guarded($request, $response, function (string $actor) use ($args): array {
            $this->stops->end((int)($args['id'] ?? 0), $actor);
            return [];
        });
    }

    private function guarded(Request $request, ResponseInterface $response, callable $fn): ResponseInterface
    {
        $user = Api::user($request);
        try {
            $allowed = $user->username !== '' && $this->stops->canTelegram($user->username);
        } catch (\Throwable) {
            $allowed = false;
        }
        if (!$allowed) return JsonResponse::error($response, 'forbidden', 403);
        try {
            return JsonResponse::ok($response, $fn('@' . strtolower($user->username)));
        } catch (\InvalidArgumentException $e) {
            return self::refused($response, $e->getMessage(), 422);
        } catch (OrderAppError $e) {
            return JsonResponse::error($response, $e->errorCode, $e->httpStatus);
        } catch (\Throwable $e) {
            try { Logger::get()->error('[tma/stops] ' . $e->getMessage()); } catch (\Throwable) {}
            return self::refused($response, 'Касса Poster не ответила, стоп не поставлен. Попробуйте ещё раз через минуту.', 502);
        }
    }

    private static function refused(ResponseInterface $r, string $message, int $status): ResponseInterface
    {
        $r->getBody()->write((string)json_encode(['ok' => false, 'error' => 'refused', 'message' => $message], JSON_UNESCAPED_UNICODE));
        return $r->withStatus($status)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    /** One log entry for the screen: no e-mails of colleagues beyond the name part. */
    private static function row(array $r): array
    {
        $actor = (string)$r['actor'];
        if (str_contains($actor, '@') && !str_starts_with($actor, '@')) $actor = strstr($actor, '@', true);
        $ended = (string)($r['ended_by'] ?? '');
        if (str_contains($ended, '@') && !str_starts_with($ended, '@')) $ended = strstr($ended, '@', true);
        return [
            'id'       => (int)$r['id'],
            'dish_id'  => (int)($r['dish_id'] ?? 0),
            'dish'     => (string)$r['dish_name'],
            'mode'     => (string)($r['mode'] ?? 'courier'),
            'reason'   => (string)$r['reason'],
            'actor'    => $actor,
            'ended_by' => $ended,
            'from'     => (int)$r['started_ts'],
            'until'    => (int)$r['until_ts'],
            'restored' => !empty($r['restored_ts']),
            'error'    => (string)($r['restore_error'] ?? ''),
        ];
    }
}
