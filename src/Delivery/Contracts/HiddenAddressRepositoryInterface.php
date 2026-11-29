<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

/**
 * Addresses a guest removed in the Mini App. Poster's API can add an address
 * to a client (with an incoming order) but can't edit or delete one, so we
 * remember which address ids to hide. Two ids per row, no personal data.
 */
interface HiddenAddressRepositoryInterface
{
    /** @return int[] Poster address ids hidden for this client */
    public function hiddenFor(int $clientId): array;

    public function hide(int $clientId, int $addressId): void;
}
