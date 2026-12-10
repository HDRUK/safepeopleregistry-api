<?php

declare(strict_types=1);

namespace HDRUK\DataAccessModule;

use RuntimeException;

/** A webhook delivery that failed verification. Respond 401 and drop it. */
final class WebhookException extends RuntimeException
{
}
