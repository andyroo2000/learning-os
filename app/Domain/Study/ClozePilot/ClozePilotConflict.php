<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class ClozePilotConflict extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'reason' => $this->reason], 409);
    }
}
