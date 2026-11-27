<?php

namespace App\Services\Outbound;

use RuntimeException;

/** A delivery that didn't go through. Permanent ones are not retried. */
class DeliveryException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, public readonly bool $permanent = false)
    {
        parent::__construct($message);
    }

    public static function permanent(string $message): self
    {
        return new self($message, permanent: true);
    }
}
