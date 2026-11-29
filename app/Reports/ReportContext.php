<?php

namespace App\Reports;

use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Who is exporting what, resolved ONLY on the server (TenantContext): the
 * browser never supplies a company id, and branch filters are matched
 * against the branches this membership may access.
 */
final class ReportContext
{
    /** @param Collection<int, Branch> $branches accessible branches */
    public function __construct(
        public readonly Company $company,
        public readonly ?Branch $branch,
        public readonly User $user,
        public readonly CompanyUser $membership,
        public readonly Collection $branches,
    ) {}

    public function timezone(): string
    {
        return $this->company->timezone ?: (string) config('saas.default_timezone', config('app.timezone'));
    }

    public function currency(): string
    {
        return $this->company->currency ?: 'TZS';
    }

    /** The branch from the branch selector (inventory reports are per branch). */
    public function currentBranch(): Branch
    {
        return $this->branch ?? abort(403, __('No branch assigned'));
    }

    /**
     * Branch ids for a report over "my branches": all accessible ones, or the one
     * selected by uuid IF it is accessible (an unknown or foreign uuid matches nothing).
     *
     * @return list<int>
     */
    public function branchIds(?string $uuid): array
    {
        return ($uuid === null || $uuid === '')
            ? $this->branches->pluck('id')->all()
            : $this->branches->where('uuid', $uuid)->pluck('id')->values()->all();
    }

    public function branchLabel(?string $uuid): string
    {
        if ($uuid === null || $uuid === '') {
            return $this->branches->count() === 1 ? $this->branches->first()->name : __('All my branches');
        }

        return $this->branches->firstWhere('uuid', $uuid)?->name ?? __('No accessible branch');
    }
}
