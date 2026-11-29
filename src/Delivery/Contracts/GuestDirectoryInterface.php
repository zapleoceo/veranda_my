<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

use App\Delivery\Domain\GuestProfile;

/**
 * Guest cards live in Poster only. This is the one door to them.
 */
interface GuestDirectoryInterface
{
    /** Exact match by phone digits (Poster clients.getClients&phone=). */
    public function findByPhone(string $phone): ?GuestProfile;

    public function get(int $clientId): ?GuestProfile;

    /** @return int new client_id */
    public function create(string $firstName, string $lastName, string $phone): int;

    /**
     * @param array{first_name?:string,last_name?:string,email?:string,birthday?:?string} $fields
     */
    public function update(int $clientId, array $fields): void;

    /**
     * Closed checks of this client, newest first.
     *
     * @return list<array{transaction_id:int, closed_at:string, sum_vnd:int, service_mode:int, products:list<array{product_id:int,name:string,count:float}>}>
     */
    public function checks(int $clientId, \DateTimeImmutable $from, \DateTimeImmutable $to): array;
}
