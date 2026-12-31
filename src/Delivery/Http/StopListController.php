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

    public const TODAY_LOG = 5;
    public const PAGE = 20;

    /** GET — what is stopped now and today's log (the last few). */
    public function index(Request $request, ResponseInterface $response): ResponseInterface
    {
        return $this->guarded($request, $response, function (): array {
            $midnight = (new \DateTimeImmutable('today', new \DateTimeZone(DishStopService::TIME_ZONE)))->getTimestamp();
            $today = array_slice($this->stops->endedPage(null, self::TODAY_LOG, $midnight), 0, self::TODAY_LOG);
            return [
                'pos'    => $this->stops->posConnected(),
                'server_time' => time(),
                'active' => array_map([self::class, 'row'], $this->stops->activeRows()),
                'log'    => array_map([self::class, 'row'], $today),
                // Anything beyond what is shown (older days or more of today) → «Вся история».
                'more'   => count($this->stops->endedPage(null, count($today) + 1)) > count($today),
            ];
        });
    }

    /** GET /stops/history?before=<id> — finished stops, PAGE at a time. */
    public function history(Request $request, ResponseInterface $response): ResponseInterface
    {
        return $this->guarded($request, $response, function () use ($request): array {
            $before = (int)($request->getQueryParams()['before'] ?? 0);
            $rows = $this->stops->endedPage($before > 0 ? $before : null, self::PAGE + 1);
            return [
                'rows' => array_map([self::class, 'row'], array_slice($rows, 0, self::PAGE)),
                'more' => count($rows) > self::PAGE,
            ];
        });
    }

    /** POST {dish_id, mode, minutes|until_date, also_courier?, reason, key} */
    public function create(Request $request, ResponseInterface $response): ResponseInterface
    {
        return $this->guarded($request, $response, function (string $actor) use ($request): array {
            $b = Api::body($request);
            $id = (int)($b['dish_id'] ?? 0);
            $name = $this->stops->activeDishName($id) ?? ($this->menu->liveCatalog()[$id]->name ?? null);
            if ($name === null) throw new \InvalidArgumentException('Этого блюда уже нет в меню Poster. Обновите экран.');
            $this->stops->add($id, $name, $actor, (string)($b['mode'] ?? ''), (int)($b['minutes'] ?? 0),
                (string)($b['reason'] ?? ''), (string)($b['key'] ?? ''), self::requestedDate($b), ($b['also_courier'] ?? false) === true);
            return [];
        });
    }

    /** POST /stops/{id}/date — edit one mode without lifting it. */
    public function changeDate(Request $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->guarded($request, $response, function () use ($request, $args): array {
            $b = Api::body($request);
            $revision = $b['revision'] ?? null;
            if (!is_int($revision) || $revision < 0) throw new \InvalidArgumentException('Обновите страницу и выберите стоп.');
            $this->stops->changeDate((int)($args['id'] ?? 0), self::requestedDate($b) ?? '', $revision);
            return [];
        });
    }

    private static function requestedDate(array $body): ?string
    {
        if (!array_key_exists('until_date', $body)) return null;
        if (!is_string($body['until_date'])) throw new \InvalidArgumentException('Выберите будущую дату по времени Вьетнама.');
        return $body['until_date'];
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
            return self::refused($response, 'Не удалось подтвердить изменение. Обновите экран и проверьте стоп.', 502);
        }
    }

    private static function refused(ResponseInterface $r, string $message, int $status): ResponseInterface
    {
        $r->getBody()->write((string)json_encode(['ok' => false, 'error' => 'refused', 'message' => $message], JSON_UNESCAPED_UNICODE));
        return $r->withStatus($status)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    /** One log entry for the screen: no e-mails of colleagues beyond the name part. */
    public static function row(array $r): array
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
            'revision' => (int)($r['revision'] ?? 0),
            'restored' => !empty($r['restored_ts']),
            'error'    => (string)($r['restore_error'] ?? ''),
        ];
    }
}
