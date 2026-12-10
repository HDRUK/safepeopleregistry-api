<?php

declare(strict_types=1);

namespace HDRUK\DataAccessModule;

use RuntimeException;

/** A non-2xx response from the DAM API. */
final class DamApiException extends RuntimeException
{
    /**
     * @param  mixed  $errors  Field errors for 400 validation failures, when sent
     * @param  mixed  $body  The decoded response body
     */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly mixed $errors = null,
        public readonly mixed $body = null,
    ) {
        parent::__construct($message, $status);
    }
}
