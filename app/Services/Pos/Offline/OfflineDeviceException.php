<?php

namespace App\Services\Pos\Offline;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A refused device request, with a stable machine-readable code the offline client acts on. */
class OfflineDeviceException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 403)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->reason, 'message' => $this->getMessage()], $this->status)
            ->header('X-Server-Time', (string) time());
    }
}
