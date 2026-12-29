<?php
declare(strict_types=1);

namespace App\Mcp\Contracts;

use App\Mcp\Domain\Caller;

/** Live staff identity plus a permanent, user-scoped receipt. */
interface StaffOrderContextInterface
{
    public function userId(Caller $caller, bool $write): int;
    /** Guest card linked to this staff member's own Telegram; null when not linked. */
    public function ownGuestId(int $userId): ?int;
    public function reserveGuestLookup(int $userId): void;
    public function claim(int $userId, string $key, string $fingerprint): ?array;
    public function finish(int $userId, string $key, array $result): void;
    public function status(int $userId, string $key): array;
}
