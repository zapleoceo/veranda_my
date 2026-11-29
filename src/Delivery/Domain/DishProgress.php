<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/** Kitchen state of one order line, as the guest sees it. */
final class DishProgress
{
    public const QUEUED  = 'queued';
    public const COOKING = 'cooking';
    public const READY   = 'ready';

    public function __construct(
        public readonly OrderLine $line,
        public readonly string    $state,
        public readonly int       $readyPortions,
        public readonly int       $portions,
        public readonly int       $remainingMin,
        public readonly float     $progress,
    ) {}

    public function toJson(): array
    {
        return [
            'product_id'     => $this->line->productId,
            'name'           => $this->line->name,
            'qty'            => $this->line->qty,
            'photo'          => $this->line->photo,
            'state'          => $this->state,
            'ready_portions' => $this->readyPortions,
            'portions'       => $this->portions,
            'remaining_min'  => $this->remainingMin,
            'progress'       => round($this->progress, 3),
        ];
    }
}
