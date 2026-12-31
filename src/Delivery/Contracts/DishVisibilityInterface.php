<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

/**
 * Visibility of one dish on the Poster register (the «Не готовим» stop).
 * Implementations must verify a write by reading it back and throw when
 * the register still shows the old state.
 */
interface DishVisibilityInterface
{
    /** @return array{dish:bool, visible:bool, globally_hidden?:bool} dish — a tech card we may hide without rewriting it */
    public function state(int $productId): array;

    /** @throws \RuntimeException when Poster refused or the read-back does not match */
    public function setVisible(int $productId, bool $visible): void;
}
