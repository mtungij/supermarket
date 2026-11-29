<div class="space-y-6">
    <x-ui.page-header :title="__('Company settings')" :description="$company->name" />
    @include('components.ui.flash')

    <section class="card max-w-2xl space-y-4" data-vat-settings>
        <div>
            <h3 class="text-lg font-semibold">{{ __('VAT') }}</h3>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ __('Applies to new sales and purchases only. Sales, purchases and receipts already recorded keep their original amounts and VAT.') }}</p>
        </div>

        <label class="flex min-h-11 items-start gap-3">
            <input type="checkbox" wire:model.live="vatEnabled" class="mt-1 size-5 rounded border-slate-300 text-brand-600" data-vat-toggle>
            <span>
                <span class="font-medium">{{ __('Enable VAT') }}</span>
                <span class="block text-sm text-slate-500 dark:text-slate-400">
                    {{ $vatEnabled ? __('VAT is calculated with each product\'s tax type (standard rate :rate%).', ['rate' => \App\Support\Decimal::trim(\App\Enums\TaxClass::Standard->defaultRate())])
                        : __('Prices are used exactly as entered. No VAT is calculated or shown.') }}
                </span>
                @if ($vatEnabled)<span class="block text-sm text-slate-500 dark:text-slate-400">{{ $inclusive ? __('Selling prices already include VAT.') : __('VAT is added on top of selling prices.') }}</span>@endif
            </span>
        </label>

        @if ($pendingOffline > 0)
            <p class="rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100" role="status" data-vat-pending-offline>
                {{ trans_choice(':count offline sale is still waiting on a till. Sync tills before changing VAT: a sale charged under the old setting goes to Offline sales review.|:count offline sales are still waiting on tills. Sync tills before changing VAT: sales charged under the old setting go to Offline sales review.', $pendingOffline) }}
            </p>
        @endif

        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
            <button type="button" wire:click="saveVat" class="btn btn-primary" @disabled($vatEnabled === $saved) data-vat-save
                    wire:confirm="{{ $vatEnabled ? __('Enable VAT for new sales and purchases?') : __('Disable VAT for new sales and purchases? Prices will be used exactly as entered.') }}">{{ __('Save') }}</button>
            <span class="text-sm text-slate-500">{{ $saved ? __('Currently: VAT enabled') : __('Currently: VAT disabled') }}</span>
        </div>

        @if ($history !== [])
            <div class="border-t border-slate-200 pt-3 text-sm dark:border-slate-700">
                <p class="mb-1 font-medium">{{ __('Recent changes') }}</p>
                <ul class="space-y-1 text-slate-500 dark:text-slate-400">
                    @foreach ($history as $h)
                        <li>{{ \Illuminate\Support\Carbon::parse($h['at'])->setTimezone($tz)->format('d/m/Y H:i') }} · {{ $h['enabled'] ? __('VAT enabled') : __('VAT disabled') }} · {{ $h['by_name'] ?? '—' }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>
</div>
