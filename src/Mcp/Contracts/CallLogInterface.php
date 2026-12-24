<?php

declare(strict_types=1);

namespace App\Mcp\Contracts;

use App\Mcp\Domain\Caller;

/** Журнал вызовов: кто, когда, каким токеном и что вызвал. */
interface CallLogInterface
{
    /** @param array<string,mixed> $arguments */
    public function record(Caller $caller, string $tool, array $arguments, bool $ok, int $durationMs): void;
}
