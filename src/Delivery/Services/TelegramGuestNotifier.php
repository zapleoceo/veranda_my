<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\GuestNotifierInterface;
use App\Infrastructure\HttpClient;
use App\Infrastructure\Logger;
use App\Infrastructure\TelegramBotClient;

/**
 * Bot messages for the Mini App. The guest can only be messaged after they
 * opened the bot or allowed it to write (the Mini App asks for that at
 * login); a refusal from Telegram is logged and ignored.
 */
final class TelegramGuestNotifier implements GuestNotifierInterface
{
    public function __construct(
        private readonly string $botToken,
        private readonly string $staffChatId,
        private readonly ?int   $staffThreadId,
    ) {}

    public function toGuest(int $tgUserId, string $html): void
    {
        $this->send((string)$tgUserId, $html, null);
    }

    public function toStaff(string $html): void
    {
        $this->send($this->staffChatId, $html, $this->staffThreadId);
    }

    private function send(string $chatId, string $html, ?int $threadId): void
    {
        if (trim($this->botToken) === '' || trim($chatId) === '' || $chatId === '0') return;
        try {
            $bot = new TelegramBotClient($this->botToken, new HttpClient(timeoutSeconds: 8), $chatId);
            if (!$bot->sendMessage($html, $threadId)) {
                Logger::get()->info('[tma/notify] not delivered', ['chat' => $chatId]);
            }
        } catch (\Throwable $e) {
            try { Logger::get()->warning('[tma/notify] failed', ['chat' => $chatId, 'err' => $e->getMessage()]); }
            catch (\Throwable) { error_log('[tma/notify] ' . $e->getMessage()); }
        }
    }
}
