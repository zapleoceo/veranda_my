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
        return ['status' => (int)($row['status'] ?? 0), 'transaction_id' => $tx > 0 ? $tx : null, 'client_id' => self::clientId($row)];
    }

    public function findIncomingByMarker(string $marker): ?int
    {
        $rows = $this->poster->client()->request('incomingOrders.getIncomingOrders', [], 'GET');
        return self::matchingIncomingId((array) $rows, $marker);
    }

    /** The service marker is the exact first line, not part of a guest comment.
     * Prefixes such as order 12 vs 123 and ambiguous duplicate markers must
     * never be accepted as proof of the requested order. */
    public static function matchingIncomingId(array $rows, string $marker): ?int
    {
        if ($marker === '') return null;
        $ids = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $first = preg_split('/\r\n|\r|\n/', (string) ($r['comment'] ?? ''), 2)[0] ?? '';
            if ($first !== $marker) continue;
            $id = (int) ($r['incoming_order_id'] ?? 0);
            if ($id <= 0) return null;
            $ids[$id] = true;
        }
        return count($ids) === 1 ? (int) array_key_first($ids) : null;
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
            'status'    => self::status($tx),
            'client_id' => self::clientId($tx),
            'instances' => KitchenHistory::liveInstances((array)($tx['history'] ?? []), $qty),
        ];
    }

    /** Missing is unknown, explicit 0 is not linked; never confuse them. */
    public static function clientId(array $row): ?int
    {
        $value = $row['client_id'] ?? null;
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) return null;
        return (int) $value >= 0 ? (int) $value : null;
    }

    /**
     * Check status as the guest should see it. Staff cancel an online order
     * at the till by removing its items and closing the empty check
     * («закрыт без оплаты», sum 0): that is a cancellation, not «handed
     * over». `sum` is before discounts, so a 100% discount still has a sum.
     */
    public static function status(array $tx): int
    {
        $status = (int)($tx['status'] ?? 1);
        if ($status === 2 && (int)($tx['sum'] ?? 0) === 0 && (int)($tx['payed_sum'] ?? 0) === 0) {
            return 3;
        }
        return $status;
    }
}
