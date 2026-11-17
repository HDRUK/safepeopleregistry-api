<?php

namespace App\Services\DataAccessModule;

use RuntimeException;

/**
 * The DAM isn't configured (503), or couldn't complete a call (502). The
 * message is safe to show to the researcher.
 */
class DataAccessModuleUnavailable extends RuntimeException
{
    public static function notConfigured(): self
    {
        return new self('Data access requests are not available yet.', 503);
    }
}
