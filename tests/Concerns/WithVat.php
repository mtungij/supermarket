<?php

namespace Tests\Concerns;

use App\Models\Company;

/**
 * Companies created by this test class have VAT ENABLED (companies.vat_enabled),
 * for the tests that verify VAT arithmetic and VAT-era documents. New companies
 * default to VAT off (see docs/vat-removal.md); Laravel calls setUpWithVat() from setUp().
 */
trait WithVat
{
    protected function setUpWithVat(): void
    {
        Company::creating(function (Company $company) {
            if (! array_key_exists('vat_enabled', $company->getAttributes())) {
                $company->vat_enabled = true;
            }
        });
    }
}
