<?php

declare(strict_types=1);

namespace App\OnlineOrder\Contracts;

use App\OnlineOrder\Domain\PaymentAccount;

/**
 * The QR payment account, editable by the owner in /admin/payments.
 */
interface PaymentAccountSourceInterface
{
    public function current(): PaymentAccount;

    /** 'db' (set in the admin), 'env' (.env fallback) or 'none'. */
    public function origin(): string;

    /** @return ?array{by:string, at:string} who saved it last */
    public function lastChange(): ?array;

    public function save(PaymentAccount $account, string $by): void;
}
