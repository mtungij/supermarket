<?php

namespace App\Support;

use App\Models\Company;
use App\Support\Tenancy\TenantContext;

/**
 * Whether a company's NEW transactions carry VAT (companies.vat_enabled, set by
 * an administrator under Company settings). Off: every tax class charges 0% and
 * prices are used exactly as entered. Historical documents always keep and show
 * the VAT stored on them. Without an explicit company, the current tenant's.
 */
final class Vat
{
    public static function enabled(?Company $company = null): bool
    {
        $company ??= app(TenantContext::class)->company();

        return (bool) ($company?->vat_enabled ?? false);
    }
}
