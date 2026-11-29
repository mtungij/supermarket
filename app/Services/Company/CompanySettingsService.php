<?php

namespace App\Services\Company;

use App\Models\Company;
use App\Models\User;
use App\Services\Support\Authorizer;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Company-level settings changed by an administrator (settings.manage).
 *
 * VAT: companies.vat_enabled. Affects only transactions created AFTER the change
 * (tax classes charge their rate, or 0%); posted sales, purchases, receipts and
 * their tax are never recalculated. Tills see a new catalogue version and refresh;
 * an offline sale charged under the old setting is sent to manager review by the
 * sync's tax check instead of being altered.
 */
class CompanySettingsService
{
    public function __construct(private readonly Authorizer $authorizer, private readonly TenantContext $tenant) {}

    public function setVat(Company $company, bool $enabled, User $actor): Company
    {
        $this->authorizer->permission($actor, 'settings.manage');
        // only the company the administrator is working in: never another tenant's
        abort_unless($this->tenant->companyId() === $company->id, 403);

        return DB::transaction(function () use ($company, $enabled, $actor) {
            $company = Company::query()->lockForUpdate()->findOrFail($company->id);
            if ($company->vat_enabled === $enabled) {
                return $company;
            }

            $settings = (array) $company->settings;
            $history = array_slice((array) ($settings['vat_history'] ?? []), -49);
            $history[] = ['enabled' => $enabled, 'by' => $actor->id, 'by_name' => $actor->name, 'at' => now()->toIso8601String()];
            $settings['vat_history'] = $history;
            $company->forceFill(['vat_enabled' => $enabled, 'settings' => $settings])->save();

            Log::info('Company VAT setting changed', ['company_id' => $company->id, 'vat_enabled' => $enabled, 'by' => $actor->id]);

            return $company;
        });
    }
}
