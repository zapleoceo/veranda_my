<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

/**
 * Messages from the bot. Never throws: a failed notification must not
 * fail an order that is already in Poster.
 */
interface GuestNotifierInterface
{
    /** Private message to the guest (HTML). */
    public function toGuest(int $tgUserId, string $html): void;

    /**
     * Private message with an optional photo (caption = $html) and inline
     * buttons: rows of ['text' => …, 'url' => …] or ['text' => …, 'web_app' => url].
     */
    public function toGuestCard(int $tgUserId, string $html, ?string $photoUrl = null, array $buttons = []): void;

    /** Message to the staff orders chat (HTML). */
    public function toStaff(string $html): void;
}
