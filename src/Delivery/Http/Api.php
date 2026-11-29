<?php

declare(strict_types=1);

namespace App\Delivery\Http;

use App\Delivery\Domain\OrderAppError;
use App\Delivery\Domain\TelegramUser;
use App\Infrastructure\Logger;
use App\Order\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared plumbing of the /order/api actions: the verified Telegram user,
 * the JSON body, and one mapping from exceptions to answers — so every
 * action is just its business call.
 */
final class Api
{
    public static function user(ServerRequestInterface $request): TelegramUser
    {
        $u = $request->getAttribute(TelegramAuthMiddleware::ATTR);
        if (!$u instanceof TelegramUser) {
            throw new OrderAppError('auth_required', 401);
        }
        return $u;
    }

    public static function body(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) return $parsed;
        $j = json_decode((string)$request->getBody(), true);
        return is_array($j) ? $j : [];
    }

    public static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now');
    }

    /** Run an action body; map refusals to JSON errors. */
    public static function run(ResponseInterface $response, callable $fn): ResponseInterface
    {
        try {
            return JsonResponse::ok($response, $fn());
        } catch (OrderAppError $e) {
            return JsonResponse::error($response, $e->errorCode, $e->httpStatus);
        } catch (\InvalidArgumentException $e) {
            // Domain validation codes (cart_empty, mode_invalid, …).
            $code = preg_match('/^[a-z_]+(:\d+)?$/', $e->getMessage()) ? $e->getMessage() : 'bad_request';
            return JsonResponse::error($response, $code, 400);
        } catch (\Throwable $e) {
            try { Logger::get()->error('[tma/api] ' . $e->getMessage(), ['at' => $e->getFile() . ':' . $e->getLine()]); }
            catch (\Throwable) { error_log('[tma/api] ' . $e->getMessage()); }
            return JsonResponse::error($response, 'internal', 500);
        }
    }
}
