<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\PosterOrderFeedInterface;
use App\Kitchen\KitchenHistory;
use App\Payday3\Contracts\PosterApiProviderInterface;

/**
 * Reads the live state of an incoming order and its check from Poster.
 * The check's history carries the Kitchen Kit events (sendtokitchen /
 * finishedcooking), parsed by the same {@see KitchenHistory} the kitchen
 * analytics use.
 */
final class PosterOrderFeed implements PosterOrderFeedInterface
{
    public function __construct(private readonly PosterApiProviderInterface $poster) {}

    public function incomingOrder(int $incomingOrderId): ?array
    {
        $resp = $this->poster->client()->request('incomingOrders.getIncomingOrder', ['incoming_order_id' => $incomingOrderId], 'GET');
        $row = is_array($resp) && isset($resp[0]) && is_array($resp[0]) ? $resp[0] : $resp;
        if (!is_array($row) || (int)($row['incoming_order_id'] ?? 0) !== $incomingOrderId) return null;
        $tx = (int)($row['transaction_id'] ?? 0);
        return ['status' => (int)($row['status'] ?? 0), 'transaction_id' => $tx > 0 ? $tx : null];
    }

    public function findIncomingByMarker(string $marker): ?int
    {
        $rows = $this->poster->client()->request('incomingOrders.getIncomingOrders', [], 'GET');
        foreach (array_reverse((array)$rows) as $r) {
            if (is_array($r) && str_contains((string)($r['comment'] ?? ''), $marker)) {
                return (int)($r['incoming_order_id'] ?? 0) ?: null;
            }
        }
        return null;
    }

    public function check(int $transactionId): ?array
    {
        $resp = $this->poster->client()->request('dash.getTransaction', [
            'transaction_id'   => $transactionId,
            'include_history'  => 'true',
            'include_products' => 'true',
        ], 'GET');
        $tx = is_array($resp) && isset($resp[0]) && is_array($resp[0]) ? $resp[0] : $resp;
        if (!is_array($tx) || (int)($tx['transaction_id'] ?? 0) !== $transactionId) return null;

        $qty = [];
        foreach ((array)($tx['products'] ?? []) as $p) {
            if (!is_array($p)) continue;
            $pid = (int)($p['product_id'] ?? 0);
            if ($pid <= 0) continue;
            $n = $p['num'] ?? $p['count'] ?? 0;
            $qty[$pid] = max($qty[$pid] ?? 0, is_numeric($n) ? (int)ceil((float)$n) : 0);
        }
        return [
            'status'    => (int)($tx['status'] ?? 1),
            'instances' => KitchenHistory::liveInstances((array)($tx['history'] ?? []), $qty),
        ];
    }
}
