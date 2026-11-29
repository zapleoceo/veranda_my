<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * Bank-transfer reference that ties a VietQR payment to a Mini App order:
 * "VR" + order number (VR352). Banks pass it through in the transfer
 * description, where SePay picks it up; we find it again with {@see find()}.
 */
final class PaymentReference
{
    public const PREFIX = 'VR';

    public static function for(int $orderId): string
    {
        if ($orderId <= 0) {
            throw new \InvalidArgumentException('order_id_invalid');
        }
        return self::PREFIX . $orderId;
    }

    /**
     * Order numbers found in a transfer description. Banks upper-case,
     * prepend their own codes and sometimes insert a space or dash
     * ("VR 352", "VR-352"); a VR glued to letters before it ("CVR352") or a
     * longer number ("VR3521") must not match VR352.
     *
     * @return int[] unique order ids in order of appearance
     */
    public static function find(string $text): array
    {
        if (!preg_match_all('/(?<![A-Z0-9])VR[\s\-]?(\d{1,9})(?!\d)/i', $text, $m)) {
            return [];
        }
        $ids = [];
        foreach ($m[1] as $d) {
            $id = (int)$d;
            if ($id > 0 && !in_array($id, $ids, true)) $ids[] = $id;
        }
        return $ids;
    }
}
