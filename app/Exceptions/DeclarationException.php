<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A User declaration rule was broken (e.g. a typed name that doesn't match the profile).
 * Renders the same 400 envelope as BaseFormRequest so clients handle every error the same way.
 */
class DeclarationException extends RuntimeException
{
    public function __construct(public readonly string $field, string $message, public readonly string $reason = 'INVALID')
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'status' => 400,
            'message' => 'Invalid argument(s)',
            'errors' => [[
                'reason' => $this->reason,
                'message' => $this->getMessage(),
                'field' => $this->field,
            ]],
        ], 400);
    }
}
