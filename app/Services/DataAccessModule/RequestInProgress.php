<?php

namespace App\Services\DataAccessModule;

use RuntimeException;

/** The researcher already has a request in progress for the project. */
class RequestInProgress extends RuntimeException
{
}
