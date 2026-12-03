<?php

declare(strict_types=1);

namespace App\Payday3\Contracts;

interface TelegramNotifierInterface
{
    /**
     * Send a plain-text message to the configured chat / thread.
     *
     * @return array{ok:bool, error?:string}
     */
    public function sendText(string $text, ?string $chatId = null, ?string $threadId = null): array;

    /**
     * Send a binary photo (raw bytes) with optional caption. Used by the
     * "send balance screenshot to Telegram" button — the server renders
     * the card as a PNG from saved and current balances.
     *
     * @return array{ok:bool, error?:string}
     */
    public function sendPhoto(string $bytes, string $mime = 'image/png', string $caption = '', ?string $chatId = null, ?string $threadId = null): array;
}
