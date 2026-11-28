<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Services\Pos\Offline\OfflineCatalogue;
use App\Services\Pos\Offline\OfflineCredentialService;
use App\Services\Pos\Offline\OfflineDeviceService;
use App\Services\Pos\Offline\OfflineFeature;
use App\Services\Pos\Offline\OfflineGrantService;
use App\Services\Pos\PosRegisterResolver;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Authenticated offline-POS endpoints (provisioning, offline sign-in grant, catalogue snapshot). */
class OfflineController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    /** Turn THIS browser into the offline till for a register of the current branch (managers only). */
    public function provision(Request $request, OfflineDeviceService $devices, PosRegisterResolver $registers): JsonResponse
    {
        $data = $request->validate(['device' => ['required', 'uuid']]);
        OfflineFeature::ensure($this->context->company());
        $branch = $this->context->branch() ?? abort(403);
        $device = $registers->device($branch, $data['device']) ?? abort(404);
        [$device, $secret] = $devices->provision($this->context->company(), $branch, $device, $request->user());

        return response()->json([
            'secret' => $secret,                              // shown once; the browser imports it as a non-extractable key
            'device' => ['uuid' => $device->uuid, 'name' => $device->name, 'receipt_paper_width' => $device->receipt_paper_width],
            'company' => ['uuid' => $this->context->company()->uuid, 'name' => $this->context->company()->name],
            'branch' => ['uuid' => $branch->uuid, 'name' => $branch->name],
            'provisioned_at' => $device->offline_provisioned_at->toIso8601String(),
            // n-th time this register was set up: part of local receipt references so a new browser never repeats old ones
            'provision_no' => $device->events()->whereIn('event', ['offline_provisioned', 'offline_reprovisioned'])->count(),
        ])->header('Cache-Control', 'no-store, private')->header('X-Server-Time', (string) time());
    }

    /** Signed: the signed-in cashier may sell offline on this register until expires_at. */
    public function session(Request $request, OfflineGrantService $grants): JsonResponse
    {
        OfflineFeature::ensure($this->context->company());
        $grant = $grants->issue($request->attributes->get('pos_device'), $this->context->branch(), $request->user());

        return response()->json(['grant' => [
            'uuid' => $grant->uuid, 'user_id' => $request->user()->id, 'user_name' => $request->user()->name,
            'permissions' => $grant->permissions, 'issued_at' => $grant->issued_at->toIso8601String(), 'expires_at' => $grant->expires_at->toIso8601String(),
        ]]);
    }

    /** Signed: end the cashier's offline grants on this register (logout / lock). */
    public function endSession(Request $request, OfflineDeviceService $devices, OfflineCredentialService $credentials): JsonResponse
    {
        $device = $request->attributes->get('pos_device');
        // a cashier with an offline PIN keeps their (time-limited) grant so they can unlock offline later;
        // without a PIN, logging out ends offline access at once (Phase 1 behaviour)
        $kept = $credentials->hasActive($device, $request->user()->id);
        if (! $kept) {
            $devices->revokeGrants($device, $request->user()->id);
        }

        return response()->json(['ok' => true, 'grant_kept' => $kept]);
    }

    /**
     * Signed: catalogue snapshot for this register, in pages (OfflineCatalogue::PAGE_SIZE products).
     * Page 1: ?since=<version> answers "unchanged" without building anything. Next pages: ?after=<id>&at=<page 1 "at">.
     */
    public function catalogue(Request $request, OfflineCatalogue $catalogue): JsonResponse
    {
        abort_unless($request->user()->can('pos.access'), 403);
        OfflineFeature::ensure($this->context->company());
        $q = $request->validate(['after' => ['nullable', 'integer', 'min:0'], 'at' => ['nullable', 'date'], 'since' => ['nullable', 'string', 'max:64']]);
        [$company, $branch, $device] = [$this->context->company(), $this->context->branch(), $request->attributes->get('pos_device')];

        if ((int) ($q['after'] ?? 0) > 0) {
            $at = CarbonImmutable::parse($q['at'] ?? now());
            abort_if($at->lt(now()->subHour()) || $at->gt(now()->addMinutes(5)), 422, 'Catalogue download expired: start again.');

            return response()->json($catalogue->page($company, $branch, $device, (int) $q['after'], $at));
        }

        $version = $catalogue->version($company, $branch, $device);
        $device->forceFill(['last_synced_at' => now()])->saveQuietly();
        if (($q['since'] ?? null) === $version) {
            $next = DB::table('product_prices')->where('company_id', $company->id)->where('effective_from', '>', now())
                ->where(fn ($w) => $w->whereNull('branch_id')->orWhere('branch_id', $branch->id))->min('effective_from');

            return response()->json(['version' => $version, 'stock_version' => $catalogue->stockVersion($company, $device), 'generated_at' => now()->toIso8601String(),
                'valid_until' => $next ? CarbonImmutable::parse($next)->toIso8601String() : null, 'unchanged' => true]);
        }

        return response()->json($catalogue->page($company, $branch, $device, 0, now()));
    }

    /** Signed: stock hints only, in pages (?after=<id>), for a till whose catalogue is unchanged. */
    public function stock(Request $request, OfflineCatalogue $catalogue): JsonResponse
    {
        abort_unless($request->user()->can('pos.access'), 403);
        OfflineFeature::ensure($this->context->company());
        $after = (int) ($request->validate(['after' => ['nullable', 'integer', 'min:0']])['after'] ?? 0);

        return response()->json($catalogue->stockPage($this->context->company(), $this->context->branch(), $request->attributes->get('pos_device'), $after));
    }
}
