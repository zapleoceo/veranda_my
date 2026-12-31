<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

use App\OnlineOrder\Domain\DeliveryAddress;
use App\Order\Domain\CartLine;

/**
 * What the guest asks for at checkout, parsed and structurally validated.
 * Money and availability are decided later on the server (live menu, quote).
 *
 * Error codes are stable strings the front end translates.
 */
final class PlaceOrderRequest
{
    public const MAX_LINES   = 40;
    public const MAX_QTY     = 50;
    public const MAX_COMMENT = 400;

    /** @param CartLine[] $lines */
    private function __construct(
        public readonly array            $lines,
        public readonly string           $mode,
        public readonly string           $payMethod,
        public readonly string           $comment,
        public readonly ?int             $addressId,
        public readonly ?DeliveryAddress $newAddress,
        public readonly ?string          $time,
        /** The guest's own name for a new address («Дом», «Работа»…); not part of the address text. */
        public readonly string           $label = '',
    ) {}

    /** @throws \InvalidArgumentException with an error code */
    public static function fromInput(array $b, bool $requireExplicitTime = false): self
    {
        $lines = [];
        foreach ((array)($b['items'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $line = CartLine::fromInput($row);
            if (!$line->isValid()) continue;
            if ($line->count > self::MAX_QTY) throw new \InvalidArgumentException('qty_too_large');
            // Whole portions only: a crafted 0.01 would cost 1% of the dish.
            if (floor($line->count) !== $line->count) throw new \InvalidArgumentException('qty_invalid');
            foreach ($line->modifications as $m) {
                if (floor($m['count']) !== $m['count'] || $m['count'] > self::MAX_QTY) throw new \InvalidArgumentException('qty_invalid');
            }
            $lines[] = $line;
        }
        if (!$lines) throw new \InvalidArgumentException('cart_empty');
        if (count($lines) > self::MAX_LINES) throw new \InvalidArgumentException('cart_too_large');

        $mode = $b['mode'] ?? null;
        if (!in_array($mode, [GuestOrder::MODE_DELIVERY, GuestOrder::MODE_PICKUP], true)) {
            throw new \InvalidArgumentException('mode_invalid');
        }
        $pay = (string)($b['pay'] ?? '');
        if (!in_array($pay, [GuestOrder::PAY_QR, GuestOrder::PAY_CASH, GuestOrder::PAY_DEPOSIT], true)) {
            throw new \InvalidArgumentException('pay_invalid');
        }

        $comment = trim((string)($b['comment'] ?? ''));
        if (mb_strlen($comment) > self::MAX_COMMENT) {
            $comment = mb_substr($comment, 0, self::MAX_COMMENT);
        }

        $addressId = null; $newAddress = null; $label = '';
        if ($mode === GuestOrder::MODE_DELIVERY) {
            $id = (int)($b['address_id'] ?? 0);
            if ($id > 0) {
                $addressId = $id;
            } elseif (is_array($b['address'] ?? null)) {
                $a = DeliveryAddress::fromInput($b['address']);
                if (!$a->isValid()) throw new \InvalidArgumentException('address_invalid');
                if (mb_strlen($a->fullText()) > 300) throw new \InvalidArgumentException('address_too_long');
                $newAddress = $a;
                $label = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($b['address']['label'] ?? '')) ?? ''), 0, 30);
            } else {
                throw new \InvalidArgumentException('address_required');
            }
        }

        $time = $b['time'] ?? '';
        if (!is_string($time)) throw new \InvalidArgumentException('time_invalid');
        $time = trim($time);
        if ($requireExplicitTime && $time === '') throw new \InvalidArgumentException('time_required');
        if ($time === '' || $time === 'asap') {
            $time = null;
        } elseif (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new \InvalidArgumentException('time_invalid');
        }

        return new self($lines, $mode, $pay, $comment, $addressId, $newAddress, $time, $label);
    }

    /**
     * The requested time as a moment: today, or tomorrow when it already
     * passed. Must be at least $minLeadMin minutes away.
     *
     * @throws \InvalidArgumentException time_too_soon
     */
    public function scheduledAt(\DateTimeImmutable $now, int $minLeadMin): ?\DateTimeImmutable
    {
        if ($this->time === null) return null;
        [$h, $m] = array_map('intval', explode(':', $this->time));
        $at = $now->setTime($h, $m);
        if ($at <= $now) $at = $at->modify('+1 day');
        if ($at < $now->modify('+' . $minLeadMin . ' minutes')) {
            throw new \InvalidArgumentException('time_too_soon');
        }
        return $at;
    }
}
