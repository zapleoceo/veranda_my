<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * What the guest ordered, frozen at checkout: enough to show the order and
 * its kitchen progress without re-reading the menu (which may change).
 */
final class OrderLine
{
    public function __construct(
        public readonly int    $productId,
        public readonly string $name,
        public readonly float  $qty,
        public readonly int    $sumVnd,
        public readonly int    $prepMin,
        public readonly bool   $cooked,
        public readonly string $photo = '',
    ) {}

    /** Whole portions the kitchen tracks (Poster counts pieces, 0.5 rounds up). */
    public function portions(): int
    {
        return max(1, (int)ceil($this->qty - 1e-9));
    }

    public static function fromArray(array $r): self
    {
        return new self(
            productId: (int)($r['product_id'] ?? 0),
            name:      (string)($r['name'] ?? ''),
            qty:       (float)($r['qty'] ?? 1),
            sumVnd:    (int)($r['sum_vnd'] ?? 0),
            prepMin:   max(0, (int)($r['prep_min'] ?? 0)),
            cooked:    (bool)($r['cooked'] ?? true),
            photo:     (string)($r['photo'] ?? ''),
        );
    }

    public function toArray(): array
    {
        return [
            'product_id' => $this->productId,
            'name'       => $this->name,
            'qty'        => $this->qty,
            'sum_vnd'    => $this->sumVnd,
            'prep_min'   => $this->prepMin,
            'cooked'     => $this->cooked,
            'photo'      => $this->photo,
        ];
    }
}
