<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

interface LinkExpanderInterface
{
    /** Where a short link finally points, or null if it can't be followed. */
    public function expand(string $url): ?string;
}
