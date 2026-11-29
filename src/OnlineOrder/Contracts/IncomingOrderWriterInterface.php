<?php

declare(strict_types=1);

namespace App\OnlineOrder\Contracts;

use App\OnlineOrder\Domain\IncomingOrderDraft;

/**
 * The single place that talks to Poster incomingOrders.createIncomingOrder.
 */
interface IncomingOrderWriterInterface
{
    /**
     * @return int Poster incoming_order_id
     * @throws \RuntimeException on Poster failure or an empty answer
     */
    public function write(IncomingOrderDraft $draft): int;
}
