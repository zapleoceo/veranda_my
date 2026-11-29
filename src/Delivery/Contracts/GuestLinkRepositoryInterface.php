<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

/**
 * Telegram account → Poster client. The only guest data we keep, and it is
 * two ids: no names, no phones.
 */
interface GuestLinkRepositoryInterface
{
    public function clientIdFor(int $tgUserId): ?int;

    public function link(int $tgUserId, int $clientId): void;

    public function unlink(int $tgUserId): void;
}
