<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithTenant;
use App\Models\PosDevice;
use App\Services\Company\CompanySettingsService;
use App\Support\Tenancy\TenantContext;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Company settings for administrators (settings.manage): VAT on new transactions. */
#[Layout('components.layouts.tenant')]
#[Title('Company settings')]
class CompanySettings extends Component
{
    use InteractsWithTenant;

    public bool $vatEnabled = false;

    public function mount(): void
    {
        $this->authorize('settings.manage');
        $this->vatEnabled = (bool) $this->company()->vat_enabled;
    }

    public function saveVat(CompanySettingsService $settings): void
    {
        $this->authorize('settings.manage');
        $company = $settings->setVat($this->company(), $this->vatEnabled, $this->actor());
        app(TenantContext::class)->company()?->setRawAttributes($company->getAttributes(), true);   // this request sees it too
        session()->flash('status', $company->vat_enabled
            ? __('VAT enabled. New sales and purchases use the VAT rates of each product\'s tax type.')
            : __('VAT disabled. New sales and purchases use prices exactly as entered.'));
    }

    public function render(): View
    {
        $company = $this->company();

        return view('livewire.settings.company-settings', [
            'company' => $company,
            'saved' => (bool) $company->vat_enabled,
            'inclusive' => (bool) data_get($company->settings, 'prices_include_tax', true),
            'history' => array_reverse(array_slice((array) data_get($company->settings, 'vat_history', []), -5)),
            'pendingOffline' => (int) PosDevice::query()->sum('offline_pending_count'),
            'tz' => $company->timezone ?: config('app.timezone'),
        ]);
    }
}
