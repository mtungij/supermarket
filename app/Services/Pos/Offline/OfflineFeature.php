<?php

namespace App\Services\Pos\Offline;

use App\Models\Company;

/**
 * Production switch for offline selling (config/pos.php -> offline.enabled / offline.companies).
 *
 * When a company is NOT allowed: no register can be set up, no new offline
 * grant, PIN or catalogue is issued. Sales already on tills can ALWAYS still
 * be synchronised (sync, status, access list, unlock audit), so switching the
 * feature off for a rollback never strands cash sales.
 */
final class OfflineFeature
{
    public static function allowed(?Company $company): bool
    {
        if ($company === null || ! config('pos.offline.enabled')) {
            return false;
        }
        $only = array_filter(array_map('trim', (array) config('pos.offline.companies', [])));

        return $only === [] || in_array($company->uuid, $only, true);
    }

    /** @throws OfflineDeviceException */
    public static function ensure(?Company $company): void
    {
        if (! self::allowed($company)) {
            throw new OfflineDeviceException('offline_off', __('Offline selling is not enabled for this company.'), 403);
        }
    }
}
