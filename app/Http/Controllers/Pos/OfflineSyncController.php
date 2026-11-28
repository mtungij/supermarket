<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Services\Pos\Offline\OfflineSyncService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Device-bound offline sales API (see docs/offline-pos-design.md §7).
 * Runs behind auth + tenant + can:pos.access + pos.device:sync + throttle:pos-sync.
 * Company, branch and register come from the server context and the signed
 * device header, never from the request body.
 */
class OfflineSyncController extends Controller
{
    public const MAX_BYTES = 1_048_576;           // 1 MB per request

    public function __construct(private readonly TenantContext $context) {}

    public function store(Request $request, OfflineSyncService $sync): JsonResponse
    {
        if (strlen((string) $request->getContent()) > self::MAX_BYTES) {
            return response()->json(['code' => 'payload_too_large', 'message' => __('Send fewer sales per request.')], 413);
        }
        $data = $request->validate([
            'sales' => ['required', 'array', 'min:1', 'max:'.OfflineSyncService::MAX_BATCH],
            'sales.*.sale' => ['required', 'array'],
            'sales.*.checksum' => ['nullable', 'string', 'size:64'],
        ]);
        $device = $request->attributes->get('pos_device');
        $results = $sync->submit($this->context->company(), $this->context->branch(), $device, $request->user(), $data['sales']);
        $device->forceFill(['last_synced_at' => now()])->saveQuietly();

        return response()->json(['results' => $results, 'server_time' => now()->toIso8601String()]);
    }

    public function status(Request $request, OfflineSyncService $sync): JsonResponse
    {
        $data = $request->validate(['client_uuids' => ['required', 'array', 'min:1', 'max:100'], 'client_uuids.*' => ['required', 'uuid']]);

        return response()->json(['results' => $sync->statuses($this->context->company(), $request->attributes->get('pos_device'), $data['client_uuids'])]);
    }
}
