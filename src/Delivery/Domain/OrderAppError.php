<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * A refusal the guest should see: a stable error code (translated by the
 * front end) and the HTTP status to answer with.
 */
final class OrderAppError extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $httpStatus = 400, ?\Throwable $previous = null)
    {
        parent::__construct($errorCode, 0, $previous);
    }
}
