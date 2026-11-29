<?php

namespace App\Enums;

use App\Models\Company;
use App\Support\Vat;

enum TaxClass: string
{
    case Standard = 'standard';
    case ZeroRated = 'zero_rated';
    case Exempt = 'exempt';

    public function label(): string
    {
        return match ($this) {
            self::Standard => 'Standard rate (VAT)',
            self::ZeroRated => 'Zero-rated',
            self::Exempt => 'Exempt',
        };
    }

    /**
     * Rate in percent (decimal string) for a NEW transaction of $company: the
     * class rate while the company has VAT enabled, 0 for every class when it
     * does not. Checkout, the POS, the offline catalogue and sync, purchase
     * defaults and the stock valuation all read it here.
     */
    public function rateFor(Company $company): string
    {
        return Vat::enabled($company) ? $this->defaultRate() : '0.00';
    }

    /** The class's VAT rate in percent (when VAT applies). */
    public function defaultRate(): string
    {
        return match ($this) {
            self::Standard => (string) config('inventory.tax_rates.standard', '18.00'),
            self::ZeroRated, self::Exempt => '0.00',
        };
    }
}
