<?php

declare(strict_types=1);

namespace App\Kitchen;

/**
 * Turns a Poster transaction history (dash.getTransaction include_history)
 * into per-dish kitchen instances: when each portion went to the kitchen
 * ("sendtokitchen") and when the cook pressed «Готово» in Kitchen Kit
 * ("finishedcooking").
 *
 * Pure and stateless; shared by the kitchen analytics sync
 * ({@see \App\Classes\KitchenAnalytics}) and the guest order tracker, so
 * both read the kitchen the same way.
 */
final class KitchenHistory
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    /**
     * @param array<int,array>   $history         Poster history events
     * @param array<int,int>     $productQtyById  quantity per product id in the check
     * @return array<int, list<array{sent:?string, ready:?string, was_deleted:bool}>>
     *         keyed by product id; times are local 'Y-m-d H:i:s'
     */
    public static function instances(array $history, array $productQtyById): array
    {
        $sendTimesById = [];
        $firstSendById = [];
        $finishTimesById = [];
        $deletedCount = [];
        $sendTotalById = [];
        $maxCountById = [];

        foreach ($history as $event) {
            if (!is_array($event)) continue;
            $type = $event['type_history'] ?? null;
            $time = isset($event['time']) ? self::formatTimestamp((int)$event['time']) : null;

            if ($type === 'sendtokitchen') {
                $items = self::sentProducts($event['value_text'] ?? []);
                foreach ($items as $item) {
                    if (!is_array($item)) continue;
                    $pId = (int)($item['product_id'] ?? 0);
                    if ($pId <= 0) continue;
                    $count = array_key_exists('count', $item) ? (int)$item['count'] : 1;
                    if ($count <= 0) continue;
                    if (!isset($sendTimesById[$pId])) $sendTimesById[$pId] = [];
                    if (!isset($firstSendById[$pId]) && $time) $firstSendById[$pId] = $time;
                    $sendTotalById[$pId] = ($sendTotalById[$pId] ?? 0) + $count;
                    for ($i = 0; $i < $count; $i++) $sendTimesById[$pId][] = $time;
                }
                continue;
            }

            if ($type === 'finishedcooking') {
                $pId = (int)($event['value'] ?? 0);
                if ($pId <= 0) continue;
                if (!isset($finishTimesById[$pId])) $finishTimesById[$pId] = [];
                $finishTimesById[$pId][] = $time;
                continue;
            }

            if ($type === 'deleteitem' || $type === 'delete') {
                $pId = (int)($event['value'] ?? 0);
                if ($pId <= 0) continue;
                $deletedCount[$pId] = ($deletedCount[$pId] ?? 0) + 1;
                continue;
            }

            if ($type === 'changeitemcount') {
                $pId = (int)($event['value'] ?? 0);
                if ($pId <= 0) continue;
                $count = (int)($event['value2'] ?? 0);
                if ($count > 0) {
                    $maxCountById[$pId] = max($maxCountById[$pId] ?? 0, $count);
                } else {
                    $deletedCount[$pId] = ($deletedCount[$pId] ?? 0) + 1;
                }
                continue;
            }
        }

        $instances = [];
        $pids = array_unique(array_merge(
            array_map('intval', array_keys($productQtyById)),
            array_map('intval', array_keys($sendTotalById)),
            array_map('intval', array_keys($maxCountById))
        ));
        foreach ($pids as $pId) {
            if ($pId <= 0) continue;
            $qty = max(
                (int)($productQtyById[$pId] ?? 0),
                (int)($sendTotalById[$pId] ?? 0),
                (int)($maxCountById[$pId] ?? 0)
            );
            if ($qty <= 0) $qty = 1;
            $instances[$pId] = [];
            $sendList = $sendTimesById[$pId] ?? [];
            $finishList = $finishTimesById[$pId] ?? [];
            $fallbackSent = $firstSendById[$pId] ?? null;
            $fallbackReady = null;
            for ($j = count($finishList) - 1; $j >= 0; $j--) {
                if (!empty($finishList[$j])) {
                    $fallbackReady = $finishList[$j];
                    break;
                }
            }
            for ($i = 0; $i < $qty; $i++) {
                $instances[$pId][] = [
                    'sent' => $sendList[$i] ?? $fallbackSent,
                    'ready' => $finishList[$i] ?? $fallbackReady,
                    'was_deleted' => false,
                ];
            }
        }

        foreach ($deletedCount as $pId => $del) {
            $del = (int)$del;
            if ($del <= 0) continue;
            if (!isset($instances[$pId])) continue;
            for ($i = count($instances[$pId]) - 1; $i >= 0 && $del > 0; $i--) {
                if (!empty($instances[$pId][$i]['ready'])) continue;
                if (($instances[$pId][$i]['was_deleted'] ?? false) === true) continue;
                $instances[$pId][$i]['was_deleted'] = true;
                $del--;
            }
        }

        return $instances;
    }

    /**
     * Live variant for an open check. Kitchen Kit presses «Готово» once per
     * SEND, not per portion (verified on real checks, Nov 2026: two portions
     * sent together get one finishedcooking; sent separately — one each).
     * So the k-th finish event of a product closes its k-th send batch with
     * all its portions; later batches stay cooking. Portions in the check
     * that were never sent are returned with sent = null.
     *
     * @param array<int,int> $productQtyById quantity per product id in the check
     * @return array<int, list<array{sent:?string, ready:?string, was_deleted:bool}>>
     */
    public static function liveInstances(array $history, array $productQtyById): array
    {
        $batches = []; $finishes = []; $deleted = [];
        foreach ($history as $event) {
            if (!is_array($event)) continue;
            $type = $event['type_history'] ?? null;
            $time = isset($event['time']) ? self::formatTimestamp((int)$event['time']) : null;
            if ($type === 'sendtokitchen') {
                foreach (self::sentProducts($event['value_text'] ?? []) as $item) {
                    if (!is_array($item)) continue;
                    $pid = (int)($item['product_id'] ?? 0);
                    $count = array_key_exists('count', $item) ? (int)$item['count'] : 1;
                    if ($pid > 0 && $count > 0) $batches[$pid][] = [$time, $count];
                }
            } elseif ($type === 'finishedcooking') {
                $pid = (int)($event['value'] ?? 0);
                if ($pid > 0) $finishes[$pid][] = $time;
            } elseif ($type === 'deleteitem' || $type === 'delete') {
                $pid = (int)($event['value'] ?? 0);
                if ($pid > 0) $deleted[$pid] = ($deleted[$pid] ?? 0) + 1;
            }
        }

        $out = [];
        $pids = array_unique(array_merge(array_map('intval', array_keys($productQtyById)), array_map('intval', array_keys($batches))));
        foreach ($pids as $pid) {
            $list = [];
            foreach ($batches[$pid] ?? [] as $k => [$sent, $count]) {
                for ($i = 0; $i < $count; $i++) {
                    $list[] = ['sent' => $sent, 'ready' => $finishes[$pid][$k] ?? null, 'was_deleted' => false];
                }
            }
            for ($i = count($list); $i < (int)($productQtyById[$pid] ?? 0); $i++) {
                $list[] = ['sent' => null, 'ready' => null, 'was_deleted' => false];
            }
            // Deleted portions: drop not-ready ones from the end.
            $del = (int)($deleted[$pid] ?? 0);
            for ($i = count($list) - 1; $i >= 0 && $del > 0; $i--) {
                if ($list[$i]['ready'] !== null) continue;
                $list[$i]['was_deleted'] = true;
                $del--;
            }
            $out[$pid] = $list;
        }
        return $out;
    }

    /**
     * `sendtokitchen.value_text` comes in two shapes: a flat list
     * [{"product_id":128,"count":1}] (old) or {"products":[…],"deviceId":"…"}
     * (current), sometimes as a JSON string. Understand all of them.
     */
    public static function sentProducts(mixed $valueText): array
    {
        if (is_string($valueText)) {
            $decoded = json_decode($valueText, true);
            $valueText = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($valueText)) return [];
        if (isset($valueText['products']) && is_array($valueText['products'])) {
            return $valueText['products'];
        }
        return $valueText;
    }

    /** Poster history time is Unix milliseconds → local Nha Trang time. */
    public static function formatTimestamp(int $ms): string
    {
        $dt = new \DateTime('@' . round($ms / 1000));
        $dt->setTimezone(new \DateTimeZone(self::TIMEZONE));
        return $dt->format('Y-m-d H:i:s');
    }
}
