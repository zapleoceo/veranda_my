<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

/**
 * Incoming bank transfers seen by SePay (table sepay_transactions).
 */
interface IncomingPaymentsInterface
{
    /**
     * @return list<array{sepay_id:int, amount_vnd:int, text:string, at:string}>
     *         incoming transfers since $since, oldest first
     */
    public function since(\DateTimeImmutable $since): array;
}
