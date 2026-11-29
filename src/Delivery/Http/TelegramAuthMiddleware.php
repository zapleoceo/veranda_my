<?php

declare(strict_types=1);

namespace App\Delivery\Http;

use App\Delivery\Infrastructure\InitDataValidator;
use App\Order\Http\JsonResponse;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Every /order/api request carries Telegram's signed launch data in the
 * X-Telegram-Init-Data header. It is verified here and the Telegram user
 * is handed to the action as the `tg_user` request attribute.
 *
 * Stateless on purpose: Telegram Web opens Mini Apps in an iframe where
 * our session cookie is third-party and dropped. A custom header also
 * makes the API unreachable for cross-site forms (no CSRF surface): a
 * browser can't attach it cross-origin without a CORS preflight we never
 * answer.
 */
final class TelegramAuthMiddleware implements MiddlewareInterface
{
    public const ATTR = 'tg_user';
    public const HEADER = 'X-Telegram-Init-Data';

    public function __construct(
        private readonly InitDataValidator        $validator,
        private readonly ResponseFactoryInterface $responses,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = $this->validator->user($request->getHeaderLine(self::HEADER));
        if ($user === null) {
            return JsonResponse::error($this->responses->createResponse(), 'auth_required', 401)
                ->withHeader('Cache-Control', 'no-store');
        }
        return $handler->handle($request->withAttribute(self::ATTR, $user))
            ->withHeader('Cache-Control', 'no-store');
    }
}
