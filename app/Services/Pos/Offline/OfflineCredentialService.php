<?php

namespace App\Services\Pos\Offline;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\PosDevice;
use App\Models\PosOfflineCredential;
use App\Models\PosOfflineGrant;
use App\Models\PosOfflineUnlockEvent;
use App\Models\User;
use App\Services\Support\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Offline PIN unlock: the server side.
 *
 * Security design (docs/offline-pos-design.md §10):
 *  - A credential is issued only ONLINE, on a provisioned register (signed
 *    request), to the signed-in cashier who re-enters their ACCOUNT
 *    PASSWORD (rate limited). The password is checked and forgotten.
 *  - The PIN never reaches the server. The server returns a one-time random
 *    256-bit pepper which the till imports as a NON-EXTRACTABLE HMAC key;
 *    the till stores only HMAC(pepper, PBKDF2-SHA256(PIN, salt, 600k)).
 *    The pepper is not kept here: a database leak reveals nothing.
 *  - One active credential per cashier and register; a new PIN revokes the
 *    old one. Re-provisioning, turning offline off, revoking the register,
 *    a manager reset or the cashier losing POS rights end it.
 *  - Tills fetch accessSnapshot() whenever they are online and DROP every
 *    credential/grant not listed (fail closed once the update arrives).
 *  - Unlock never grants server access: offline sales still pass every
 *    sync check (grant, register history, credential state at the sale time).
 */
class OfflineCredentialService
{
    public const KDF = 'pbkdf2-sha256:600000';

    public const MAX_PASSWORD_TRIES = 5;

    public function __construct(private readonly Authorizer $authorizer) {}

    /** @return array{0: PosOfflineCredential, 1: string} credential + one-time pepper (base64url) */
    public function issue(Company $company, Branch $branch, PosDevice $device, User $user, string $password): array
    {
        $key = 'pos-pin:'.$device->id.':'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::MAX_PASSWORD_TRIES)) {
            throw BusinessRuleException::make('password', __('Too many wrong passwords. Try again in :m minutes.', ['m' => (int) ceil(RateLimiter::availableIn($key) / 60)]));
        }
        if (! Hash::check($password, (string) $user->password)) {
            RateLimiter::hit($key, 600);
            throw BusinessRuleException::make('password', __('The password is incorrect.'));
        }
        RateLimiter::clear($key);

        $this->authorizer->permission($user, 'pos.access');
        $this->authorizer->permission($user, 'sales.create');
        $this->authorizer->branch($user, $branch);
        if ($device->company_id !== $company->id || $device->branch_id !== $branch->id || ! $device->canSellOffline()) {
            throw BusinessRuleException::make('device', __('Offline selling is not enabled on this register.'));
        }

        $credential = DB::transaction(function () use ($company, $branch, $device, $user) {
            $this->revokeWhere(PosOfflineCredential::forCompany($company)->where('pos_device_id', $device->id)->where('user_id', $user->id), 'replaced', $user);
            $credential = new PosOfflineCredential;
            $credential->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id, 'pos_device_id' => $device->id, 'user_id' => $user->id, 'kdf' => self::KDF])->save();
            $credential->recordEvent('issued', null, 'active', $user);

            return $credential;
        });

        return [$credential, rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')];
    }

    public function revokeForDevice(PosDevice $device, string $reason, ?User $by = null): int
    {
        return $this->revokeWhere(PosOfflineCredential::forCompany($device->company_id)->where('pos_device_id', $device->id), $reason, $by);
    }

    public function revokeForUser(PosDevice $device, User $user, string $reason, ?User $by = null): int
    {
        return $this->revokeWhere(PosOfflineCredential::forCompany($device->company_id)->where('pos_device_id', $device->id)->where('user_id', $user->id), $reason, $by);
    }

    private function revokeWhere($query, string $reason, ?User $by): int
    {
        $n = 0;
        foreach ($query->whereNull('revoked_at')->get() as $credential) {
            $credential->forceFill(['revoked_at' => now(), 'revoke_reason' => mb_substr($reason, 0, 40), 'revoked_by' => $by?->id])->save();
            $credential->recordEvent('revoked', 'active', 'revoked', $by, $reason);
            $n++;
        }

        return $n;
    }

    public function hasActive(PosDevice $device, int $userId): bool
    {
        return PosOfflineCredential::forCompany($device->company_id)->where('pos_device_id', $device->id)->where('user_id', $userId)->whereNull('revoked_at')->exists();
    }

    /**
     * What this register may still use offline, as of now. Everything else
     * the till holds must be dropped.
     *
     * @return array{credentials: list<array>, grants: list<array>}
     */
    public function accessSnapshot(Company $company, PosDevice $device): array
    {
        if (! $device->canSellOffline()) {
            return ['credentials' => [], 'grants' => []];
        }
        $branch = Branch::forCompany($company)->find($device->branch_id);
        $eligible = $this->eligibleUserIds($company, $branch);

        $credentials = PosOfflineCredential::forCompany($company)->where('pos_device_id', $device->id)->whereNull('revoked_at')
            ->whereIn('user_id', $eligible)->get(['uuid', 'user_id']);
        $grants = PosOfflineGrant::forCompany($company)->where('pos_device_id', $device->id)->whereNull('revoked_at')
            ->where('expires_at', '>', now())->whereIn('user_id', $eligible)->get(['uuid', 'user_id', 'expires_at']);

        return [
            'credentials' => $credentials->map(fn ($c) => ['uuid' => $c->uuid, 'user_id' => $c->user_id])->values()->all(),
            'grants' => $grants->map(fn ($g) => ['uuid' => $g->uuid, 'user_id' => $g->user_id, 'expires_at' => $g->expires_at->toIso8601String()])->values()->all(),
        ];
    }

    /** Active members of the company who may still sell in this branch (role permissions read directly: not the signed-in user). */
    private function eligibleUserIds(Company $company, ?Branch $branch): Collection
    {
        if ($branch === null) {
            return collect();
        }

        return CompanyUser::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('is_active', true)->with('role.permissions')->get()
            ->filter(fn (CompanyUser $m) => $m->canAccessBranch($branch)
                && array_diff(['pos.access', 'sales.create'], $m->role?->permissions->pluck('slug')->all() ?? []) === [])
            ->pluck('user_id');
    }

    /**
     * Audit events reported by the till (idempotent per event uuid; bounded).
     *
     * @param  list<array>  $events
     */
    public function recordUnlockEvents(Company $company, PosDevice $device, array $events): int
    {
        $credentials = PosOfflineCredential::forCompany($company)->where('pos_device_id', $device->id)
            ->whereIn('uuid', array_filter(array_column($events, 'credential_uuid'), 'is_string'))->get()->keyBy('uuid');
        $rows = [];
        foreach (array_slice($events, 0, 200) as $e) {
            $uuid = strtolower((string) ($e['id'] ?? ''));
            if (! Str::isUuid($uuid) || ! in_array($e['type'] ?? null, ['unlocked', 'failed', 'locked_out', 'disabled'], true)) {
                continue;
            }
            $credential = $credentials[$e['credential_uuid'] ?? ''] ?? null;
            try {
                $at = CarbonImmutable::parse((string) ($e['at'] ?? ''));
            } catch (\Throwable) {
                continue;
            }
            $rows[] = [
                'company_id' => $company->id, 'pos_device_id' => $device->id, 'credential_id' => $credential?->id,
                'user_id' => $credential?->user_id, 'event_uuid' => $uuid, 'type' => $e['type'], 'failures' => min(65535, max(0, (int) ($e['failures'] ?? 0))),
                'occurred_at' => $at->utc(), 'created_at' => now(),
            ];
        }

        return $rows === [] ? 0 : PosOfflineUnlockEvent::query()->insertOrIgnore($rows);
    }
}
