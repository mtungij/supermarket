<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Services\Pos\Offline\OfflineCredentialService;
use App\Services\Pos\Offline\OfflineFeature;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Offline PIN credentials (signed device requests; see OfflineCredentialService). */
class OfflinePinController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly OfflineCredentialService $credentials) {}

    /** Online: the signed-in cashier re-enters their password; the PIN itself never comes here. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:255']]);
        OfflineFeature::ensure($this->context->company());
        [$credential, $pepper] = $this->credentials->issue($this->context->company(), $this->context->branch(), $request->attributes->get('pos_device'), $request->user(), $data['password']);

        return response()->json([
            'credential' => ['uuid' => $credential->uuid, 'user_id' => $credential->user_id, 'user_name' => $request->user()->name, 'kdf' => $credential->kdf, 'created_at' => $credential->created_at->toIso8601String()],
            'pepper' => $pepper,                     // once; imported by the till as a non-extractable key
        ])->header('Cache-Control', 'no-store, private');
    }

    /** The cashier removes their own PIN from this register. */
    public function destroy(Request $request): JsonResponse
    {
        $n = $this->credentials->revokeForUser($request->attributes->get('pos_device'), $request->user(), 'removed_by_cashier', $request->user());

        return response()->json(['revoked' => $n]);
    }

    /** What the till may still use: anything else it holds must be dropped (fail closed). */
    public function access(Request $request): JsonResponse
    {
        $device = $request->attributes->get('pos_device');
        // what the till holds (reported each time it is online): shown to managers on the POS devices page
        $r = $request->validate(['pending' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'value' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'review' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'oldest' => ['nullable', 'date']]);
        if (array_key_exists('pending', $r)) {
            $device->forceFill([
                'offline_pending_count' => (int) $r['pending'], 'offline_pending_value' => $r['value'] ?? 0, 'offline_review_count' => (int) ($r['review'] ?? 0),
                'offline_oldest_pending_at' => ! empty($r['oldest']) ? CarbonImmutable::parse($r['oldest'])->utc() : null, 'offline_reported_at' => now(),
            ])->saveQuietly();
        }
        $snapshot = OfflineFeature::allowed($this->context->company())
            ? $this->credentials->accessSnapshot($this->context->company(), $device)
            : ['credentials' => [], 'grants' => []];                       // switched off: the till drops PINs and grants (fail closed)

        return response()->json($snapshot + ['offline_enabled' => OfflineFeature::allowed($this->context->company()), 'server_time' => now()->toIso8601String()]);
    }

    public function events(Request $request): JsonResponse
    {
        $data = $request->validate(['events' => ['required', 'array', 'max:200']]);

        return response()->json(['stored' => $this->credentials->recordUnlockEvents($this->context->company(), $request->attributes->get('pos_device'), $data['events'])]);
    }
}
