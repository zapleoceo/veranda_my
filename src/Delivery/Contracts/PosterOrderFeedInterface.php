<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

/**
 * Live state of an order on the Poster side.
 */
interface PosterOrderFeedInterface
{
    /** @return ?array{status:int, transaction_id:?int, client_id?:?int} incomingOrders.getIncomingOrder */
    public function incomingOrder(int $incomingOrderId): ?array;

    /**
     * The check with its kitchen events (dash.getTransaction include_history).
     *
     * @return ?array{status:int, client_id?:?int, instances: array<int, list<array{sent:?string,ready:?string,was_deleted:bool}>>}
     */
    public function check(int $transactionId): ?array;

    /**
     * Recent incoming order whose comment contains $marker — used after a
     * timed-out create to find out whether Poster made the order anyway.
     */
    public function findIncomingByMarker(string $marker): ?int;
}
