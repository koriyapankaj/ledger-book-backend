<?php

namespace App\Exceptions;

use DomainException;
use Illuminate\Http\JsonResponse;

/**
 * A rule of the ledger was broken. The message is written for the user.
 */
class LedgerException extends DomainException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }

    /** Expected outcomes, not faults: keep them out of the error log. */
    public function report(): bool
    {
        return true;
    }
}
