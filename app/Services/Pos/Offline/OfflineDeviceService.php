<?php

namespace App\Services\Pos\Offline;

use App\Enums\PosDeviceStatus;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PosDevice;
use App\Models\PosOfflineGrant;
use App\Models\User;
use App\Services\Support\Authorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Provisioning a registered POS device for offline selling on ONE browser,
 * and verifying that browser's signed requests.
 *
 * The browser receives a random 256-bit secret exactly once, imports it as
 * a NON-EXTRACTABLE WebCrypto HMAC key (IndexedDB) and discards the raw
 * value. Every device request carries:
 *
 *   X-Pos-Device:    device uuid
 *   X-Pos-Timestamp: unix seconds (browser-corrected for server clock)
 *   X-Pos-Nonce:     16-64 random url-safe characters, never reused (replay protection)
 *   X-Pos-Signature: hex HMAC-SHA256(secret, METHOD \n URI \n TIMESTAMP \n NONCE \n sha256hex(body))
 *
 * The signature proves the request comes from the provisioned browser; the
 * cashier is still authenticated by the normal session, and tenant/branch
 * by the server-side TenantContext. Re-provisioning rotates the secret and
 * revoking/disabling the device stops it at once.
 */
class OfflineDeviceService
{
    public function __construct(private readonly Authorizer $authorizer) {}

    /** @return array{0: PosDevice, 1: string} the device and the one-time raw secret (base64url) */
    public function provision(Company $company, Branch $branch, PosDevice $device, User $actor): array
    {
        $this->authorizer->permission($actor, 'pos_devices.manage');
        $this->authorizer->branch($actor, $branch);

        if ($device->company_id !== $company->id || $device->branch_id !== $branch->id || $device->status !== PosDeviceStatus::Active) {
            throw new OfflineDeviceException('device_unknown', __('This register is not active in this branch.'), 404);
        }

        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        DB::transaction(function () use ($device, $actor, $secret) {
            $rotated = $device->offline_enabled;
            $device->forceFill([
                'offline_enabled' => true,
                'offline_secret' => $secret,
                'offline_provisioned_at' => now(),
                'offline_provisioned_by' => $actor->id,
            ])->save();
            // a new browser: grants and offline PINs of the previous one end now (sales are never touched)
            $this->revokeGrants($device);
            app(OfflineCredentialService::class)->revokeForDevice($device, 'reprovisioned', $actor);
            $device->recordEvent($rotated ? 'offline_reprovisioned' : 'offline_provisioned', null, 'offline', $actor);
        });

        return [$device, $secret];
    }

    public function disable(PosDevice $device, User $actor): void
    {
        $this->authorizer->permission($actor, 'pos_devices.manage');

        DB::transaction(function () use ($device, $actor) {
            // the key is KEPT: the till may still upload sales it already made (sync only; flagged if made after now).
            // Everything else (catalogue, grants) refuses a disabled register. Re-provisioning rotates the key.
            $device->forceFill(['offline_enabled' => false])->save();
            $this->revokeGrants($device);
            app(OfflineCredentialService::class)->revokeForDevice($device, 'offline_disabled', $actor);
            $device->recordEvent('offline_disabled', 'offline', null, $actor);
        });
    }

    public function revokeGrants(PosDevice $device, ?int $userId = null): int
    {
        return PosOfflineGrant::forCompany($device->company_id)->where('pos_device_id', $device->id)
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /**
     * Verify a signed device request against the CURRENT tenant context.
     *
     * @throws OfflineDeviceException
     */
    public function verify(Request $request, Company $company, ?Branch $branch, bool $forSync = false): PosDevice
    {
        $uuid = (string) $request->header('X-Pos-Device', '');
        $timestamp = (string) $request->header('X-Pos-Timestamp', '');
        $signature = strtolower((string) $request->header('X-Pos-Signature', ''));
        $nonce = (string) $request->header('X-Pos-Nonce', '');

        // a browser tells us where a request comes from (Fetch Metadata / Origin): only this site may call these endpoints
        $site = strtolower((string) $request->header('Sec-Fetch-Site', ''));
        $origin = (string) $request->header('Origin', '');
        if (($site !== '' && ! in_array($site, ['same-origin', 'none'], true)) || ($origin !== '' && $origin !== 'null' && rtrim($origin, '/') !== $request->getSchemeAndHttpHost())) {
            throw new OfflineDeviceException('cross_origin', __('Requests from other websites are not accepted.'), 403);
        }

        if (! preg_match('/^[0-9a-f-]{36}$/i', $uuid) || ! ctype_digit($timestamp) || ! preg_match('/^[0-9a-f]{64}$/', $signature) || ! preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce)) {
            throw new OfflineDeviceException('signature_missing', __('This browser is not set up for offline selling.'), 401);
        }

        // company-scoped lookup: another tenant's device simply does not exist here
        $device = PosDevice::forCompany($company)->withTrashed()->where('uuid', $uuid)->first();
        if ($device === null) {
            throw new OfflineDeviceException('device_unknown', __('This register is not registered for your company.'), 403);
        }

        // sync: a disabled or revoked register may still hand in sales it made earlier (the server flags later ones)
        $usable = $forSync ? ! $device->trashed() : ($device->status === PosDeviceStatus::Active && $device->offline_enabled && ! $device->trashed());
        if (! $usable || $device->offline_secret === null) {
            throw new OfflineDeviceException('device_revoked', __('Offline selling has been turned off for this register. Ask a manager.'), 403);
        }

        if ($branch === null || $device->branch_id !== $branch->id) {
            throw new OfflineDeviceException('branch_mismatch', __('This register belongs to another branch. Switch to that branch to use it.'), 409);
        }

        if (abs(time() - (int) $timestamp) > (int) config('pos.offline.signature_window', 300)) {
            throw new OfflineDeviceException('clock_skew', __('Request expired. Check the device clock.'), 401);
        }

        $raw = base64_decode(strtr($device->offline_secret, '-_', '+/'), true);
        $expected = hash_hmac('sha256', self::canonical($request->method(), $request->getRequestUri(), $timestamp, (string) $request->getContent(), $nonce), (string) $raw);

        if (! hash_equals($expected, $signature)) {
            throw new OfflineDeviceException('signature_invalid', __('This browser is no longer the provisioned one for this register.'), 401);
        }

        // a captured request cannot be played again: each nonce is accepted once within the signature window
        if (! Cache::add('pos-nonce:'.$device->id.':'.$nonce, 1, (int) config('pos.offline.signature_window', 300) * 2 + 60)) {
            throw new OfflineDeviceException('replayed', __('This request was already received.'), 409);
        }

        return $device;
    }

    /**
     * Was offline selling allowed on this register at $at? From the audit
     * history: provisioned/reprovisioned open a period, offline_disabled /
     * revoked close it.
     *
     * @return array{0: bool, 1: ?string} [allowed, closing event if not]
     */
    public function allowedAt(PosDevice $device, \DateTimeInterface $at): array
    {
        $last = $device->events()->whereIn('event', ['offline_provisioned', 'offline_reprovisioned', 'offline_disabled', 'revoked'])
            ->where('created_at', '<=', $at)->reorder('created_at', 'desc')->orderByDesc('id')->first();

        return $last !== null && in_array($last->event, ['offline_provisioned', 'offline_reprovisioned'], true) ? [true, null] : [false, $last?->event ?? 'not_provisioned'];
    }

    public static function canonical(string $method, string $uri, string $timestamp, string $body, string $nonce): string
    {
        return strtoupper($method)."\n".$uri."\n".$timestamp."\n".$nonce."\n".hash('sha256', $body);
    }
}
