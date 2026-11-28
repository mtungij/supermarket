<?php

namespace App\Services\Pos\Offline;

use App\Models\Branch;
use App\Models\PosDevice;
use App\Models\PosOfflineGrant;
use App\Models\User;
use App\Services\Support\Authorizer;

/**
 * Offline sign-in model: a cashier signs in ONLINE (normal password login)
 * on a provisioned register; the server records a time-limited grant for
 * that cashier + register. Offline, the till may keep selling for that
 * cashier until the grant expires or the cashier locks/logs out locally.
 * No password, PIN or session token is stored in the browser. Every
 * offline sale carries its grant uuid and is re-checked at sync.
 */
class OfflineGrantService
{
    /** Permissions an offline cashier needs (cash sales only). */
    public const PERMISSIONS = ['pos.access', 'sales.create'];

    /** Carried into the grant only when the cashier holds them online. */
    public const OPTIONAL = ['sales.discount'];

    public function __construct(private readonly Authorizer $authorizer) {}

    public function issue(PosDevice $device, Branch $branch, User $cashier): PosOfflineGrant
    {
        foreach (self::PERMISSIONS as $permission) {
            $this->authorizer->permission($cashier, $permission);
        }
        $this->authorizer->branch($cashier, $branch);

        $grant = new PosOfflineGrant;
        $grant->forceFill([
            'company_id' => $device->company_id,
            'branch_id' => $branch->id,
            'pos_device_id' => $device->id,
            'user_id' => $cashier->id,
            'permissions' => array_values(array_merge(self::PERMISSIONS, array_filter(self::OPTIONAL, fn ($p) => $this->authorizer->can($cashier, $p)))),
            'issued_at' => now(),
            'expires_at' => now()->addHours(max(1, (int) config('pos.offline.grant_hours', 12))),
        ])->save();

        return $grant;
    }
}
