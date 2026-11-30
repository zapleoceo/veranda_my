<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\GuestNotifierInterface;
use App\Delivery\Infrastructure\StaffNotifySettings;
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
        private readonly string               $botToken,
        private readonly StaffNotifySettings  $staff,
    ) {}

    public function toGuest(int $tgUserId, string $html): void
    {
        $this->send((string)$tgUserId, $html, null);
    }

    public function toGuestCard(int $tgUserId, string $html, ?string $photoUrl = null, array $buttons = []): void
    {
        if (trim($this->botToken) === '' || $tgUserId <= 0) return;
        $keyboard = array_map(static fn(array $row) => array_map(static fn(array $b) => isset($b['web_app'])
            ? ['text' => (string)$b['text'], 'web_app' => ['url' => (string)$b['web_app']]]
            : ['text' => (string)$b['text'], 'url' => (string)($b['url'] ?? '')], $row), $buttons);
        try {
            $bot = new TelegramBotClient($this->botToken, new HttpClient(timeoutSeconds: 10), (string)$tgUserId);
            // A QR Telegram can't fetch must not cost the guest the message.
            if ($photoUrl !== null && $photoUrl !== '' && $bot->sendPhotoWithKeyboard($photoUrl, $html, $keyboard) !== null) return;
            if ($keyboard ? $bot->sendMessageWithKeyboard($html, $keyboard) === null : !$bot->sendMessage($html)) {
                Logger::get()->info('[tma/notify] not delivered', ['chat' => $tgUserId]);
            }
        } catch (\Throwable $e) {
            try { Logger::get()->warning('[tma/notify] failed', ['chat' => $tgUserId, 'err' => $e->getMessage()]); }
            catch (\Throwable) { error_log('[tma/notify] ' . $e->getMessage()); }
        }
    }

    /** Only when the owner switched it on in /admin/payments, to the group/topic chosen there. */
    public function toStaff(string $html): void
    {
        if (!$this->staff->enabled()) return;
        $this->send($this->staff->chatId(), $html, $this->staff->threadId());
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
