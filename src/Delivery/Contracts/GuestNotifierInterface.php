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

    /** Message to the staff orders chat (HTML). */
    public function toStaff(string $html): void;
}
