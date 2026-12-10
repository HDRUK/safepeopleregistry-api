<?php

namespace App\Services\DataAccessModule;

use RuntimeException;

/** The project has no data custodians to address a request to. The message is safe to show. */
class ProjectHasNoCustodians extends RuntimeException
{
}
