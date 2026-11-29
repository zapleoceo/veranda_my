<?php

declare(strict_types=1);

namespace App\OnlineOrder\Services;

use App\Infrastructure\Logger;
use App\OnlineOrder\Contracts\IncomingOrderWriterInterface;
use App\OnlineOrder\Domain\IncomingOrderDraft;
use App\Order\Domain\CartLine;
use App\Payday3\Contracts\PosterApiProviderInterface;

/**
 * Wire format for incomingOrders.createIncomingOrder (form-encoded POST),
 * with the Poster quirks verified live in June 2026:
 *
 *   - phone must be bare digits: "+84…" fails with error 155;
 *   - any 4-byte UTF-8 character (emoji) NULLs the whole field (utf8mb3);
 *   - when client_address is present Poster shows ITS address1 as the order
 *     address and ignores the flat `address`, so address1 carries the full line;
 *   - delivery_price is in minor units (VND × 100).
 */
final class PosterIncomingOrderWriter implements IncomingOrderWriterInterface
{
    public function __construct(
        private readonly PosterApiProviderInterface $poster,
        private readonly int                        $spotId,
    ) {}

    public function write(IncomingOrderDraft $d): int
    {
        $params = self::params($d, $this->spotId);

        try {
            $resp = $this->poster->client()->request('incomingOrders.createIncomingOrder', $params, 'POST');
        } catch (\Throwable $e) {
            $this->logErr('createIncomingOrder failed', ['err' => $e->getMessage(), 'items' => count($d->lines)]);
            throw new \RuntimeException('Poster API: ' . $e->getMessage(), 0, $e);
        }

        $orderId = 0;
        if (is_array($resp)) {
            $orderId = (int)($resp['incoming_order_id'] ?? $resp['response']['incoming_order_id'] ?? 0);
        } elseif (is_numeric($resp)) {
            $orderId = (int)$resp;
        }
        if ($orderId <= 0) {
            $this->logErr('createIncomingOrder: no id', ['resp' => json_encode($resp, JSON_UNESCAPED_UNICODE)]);
            throw new \RuntimeException('Poster API: заказ не создан (пустой ответ)');
        }
        return $orderId;
    }

    /** Pure mapping draft → Poster params (public for tests). */
    public static function params(IncomingOrderDraft $d, int $spotId): array
    {
        $params = [
            'spot_id'      => $spotId,
            'phone'        => ltrim(trim($d->phone), '+'),
            'first_name'   => self::posterSafe($d->firstName),
            'service_mode' => $d->serviceMode,
            'products'     => array_map(static fn(CartLine $l) => self::lineToProduct($l), array_values($d->lines)),
            'comment'      => self::posterSafe($d->comment),
        ];
        if ($params['phone'] === '') unset($params['phone']);
        if ($d->lastName !== '')  $params['last_name'] = self::posterSafe($d->lastName);
        if ($d->email !== null && $d->email !== '') $params['email'] = $d->email;
        if ($d->clientId > 0)     $params['client_id'] = $d->clientId;
        if ($d->deliveryTime !== null) $params['delivery_time'] = $d->deliveryTime->format('Y-m-d H:i:s');

        if ($d->serviceMode === IncomingOrderDraft::MODE_DELIVERY && $d->address !== null) {
            $full = self::posterSafe($d->address->fullText());
            $params['address'] = $full;
            $clientAddress = ['address1' => $full];
            if ($d->address->apartment !== '') $clientAddress['address2'] = self::posterSafe($d->address->apartment);
            if ($d->address->note !== '')      $clientAddress['comment']  = self::posterSafe($d->address->note);
            if ($d->address->point !== null) {
                $clientAddress['lat'] = (string)$d->address->point->lat;
                $clientAddress['lng'] = (string)$d->address->point->lng;
            }
            $params['client_address'] = $clientAddress;
        }
        if ($d->deliveryPriceVnd > 0) {
            $params['delivery_price'] = $d->deliveryPriceVnd * 100;
        }
        if ($d->prepaidVnd > 0) {
            // createIncomingOrder «payment»: type 1 = paid in advance, sum in minor units.
            $params['payment'] = ['type' => 1, 'sum' => $d->prepaidVnd * 100, 'currency' => 'VND'];
        }
        return $params;
    }

    /**
     * products[n][product_id|count|modificator_id|modification]; add-ons go as
     * the {"m","a"} JSON transactions.addTransactionProduct also uses.
     */
    private static function lineToProduct(CartLine $l): array
    {
        $row = ['product_id' => $l->productId, 'count' => $l->count];
        if ($l->modificatorId > 0) {
            $row['modificator_id'] = $l->modificatorId;
        }
        if ($l->modifications) {
            $row['modification'] = json_encode(
                array_map(static fn(array $m) => ['m' => $m['id'], 'a' => $m['count']], $l->modifications),
                JSON_UNESCAPED_UNICODE,
            ) ?: '';
        }
        return $row;
    }

    /** Strip supplementary-plane characters (emoji) Poster's utf8mb3 storage can't hold. */
    public static function posterSafe(string $s): string
    {
        return trim((string)preg_replace('/[\x{10000}-\x{10FFFF}\x{FE0F}\x{200D}]/u', '', $s));
    }

    private function logErr(string $msg, array $ctx): void
    {
        try { Logger::get()->error('[incoming-order] ' . $msg, $ctx); }
        catch (\Throwable $_) { error_log('[incoming-order] ' . $msg . ' ' . json_encode($ctx, JSON_UNESCAPED_UNICODE)); }
    }
}
