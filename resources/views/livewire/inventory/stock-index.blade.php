@use('App\Support\Decimal')
<div class="space-y-6">
    <x-ui.page-header :title="__('Stock on hand')" :description="__(':branch · balances are read-only and change only through receipts, adjustments and transfers.', ['branch' => $branch->name])">
        <x-slot:actions>
            <x-ui.pdf-button :report="['stock' => 'stock', 'low' => 'stock-low', 'expiry' => 'stock-expiry'][$tab] ?? 'stock'" :params="$tab === 'stock' ? $pdf : []" />
            @if ($tab === 'stock')
                {{-- report option: the same PDF with SKU and category columns (landscape) --}}
                <x-ui.pdf-button report="stock" :params="$pdf + ['details' => 1]" :label="__('PDF with SKU & category')" />
            @endif
        </x-slot:actions>
    </x-ui.page-header>
    @include('components.ui.flash')

    @php($matching = $totals['products'] ?? $products?->total())
    <div class="space-y-3" data-valuation @if ($totals === null) wire:init="loadValuation" data-valuation-pending @endif>
        <p class="text-sm text-slate-500 dark:text-slate-400" data-valuation-scope>
            @if ($matching === null)
                {{ __('Calculating totals for every matching product…') }}
            @elseif ($filtered)
                {{ __('Figures below cover all :n products matching the filters (every page, not only the page shown).', ['n' => number_format($matching)]) }}
            @else
                {{ __('Figures below cover all :n active products of this branch.', ['n' => number_format($matching)]) }}
            @endif
        </p>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @if ($totals === null)
                @foreach ([__('Total Buy Value'), __('Total Expected Sales'), __('Total Expected Profit'), __('Products at Loss')] as $label)
                    <div class="card animate-pulse" aria-busy="true">
                        <p class="text-sm font-medium text-slate-500 dark:text-slate-400">{{ $label }}</p>
                        <p class="mt-2 text-2xl font-semibold text-slate-300 dark:text-slate-600">{{ __('Calculating…') }}</p>
                    </div>
                @endforeach
            @else
                <x-ui.stat-card :label="__('Total Buy Value')" :value="Decimal::format($totals['buying_value'])" :hint="__('Sellable stock at buying cost (:currency)', ['currency' => $currency])" icon="wallet" />
                <x-ui.stat-card :label="__('Total Expected Sales')" :value="Decimal::format($totals['sales_value'])" :hint="$inclusive ? __('At current selling prices, excl. VAT') : __('At current selling prices')" icon="tag" />
                <div class="card" data-projected-profit>
                    <p class="text-sm font-medium text-slate-500 dark:text-slate-400">{{ __('Total Expected Profit') }}</p>
                    <p @class(['mt-2 text-2xl font-semibold tabular-nums', 'text-red-600 dark:text-red-400' => Decimal::isNegative($totals['profit'])])>{{ Decimal::format($totals['profit']) }}</p>
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ $totals['margin'] === null ? __('Margin: —') : __('Margin: :m%', ['m' => Decimal::trim($totals['margin'])]) }} · {{ __('before operating expenses') }}</p>
                </div>
                <div class="card" data-products-at-loss>
                    <p class="text-sm font-medium text-slate-500 dark:text-slate-400">{{ __('Products at Loss') }}</p>
                    <p @class(['mt-2 text-2xl font-semibold tabular-nums', 'text-red-600 dark:text-red-400' => $totals['negative_margin'] > 0])>{{ number_format($totals['negative_margin']) }}</p>
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ $inclusive ? __('Selling price (excl. VAT) is below buying cost') : __('Selling price is below buying cost') }}</p>
                </div>
            @endif
            <x-ui.stat-card :label="__('Low stock')" :value="number_format($lowStockCount)" :hint="__('Whole branch')" icon="chart" />
            <x-ui.stat-card :label="__('Expiring within :days days', ['days' => $expiryDays])" :value="number_format($expiringCount)" :hint="__('Lots, whole branch · in transit out: :value', ['value' => Decimal::format($inTransitOut)])" icon="shield" />
        </div>
        @if ($totals !== null)
            <p class="rounded-xl bg-slate-50 px-4 py-3 text-sm text-slate-600 dark:bg-slate-800 dark:text-slate-300" data-onhand-breakdown>
                {{ __('All stock on hand at cost: :total. Not sellable and left out of the projection: expired :expired, quarantine / inactive locations :quarantine.', [
                    'total' => Decimal::format($totals['on_hand_value']), 'expired' => Decimal::format($totals['expired_value']), 'quarantine' => Decimal::format($totals['unavailable_value']),
                ]) }}
            </p>
            @if ($totals['missing_cost'] > 0 || $totals['missing_price'] > 0)
                <p class="rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100" role="status" data-valuation-missing>
                    {{ __('Not counted as zero: :cost products with stock have no average cost and :price have no selling price. Their profit is unknown and left out of the profit total (based on :n products).', [
                        'cost' => $totals['missing_cost'], 'price' => $totals['missing_price'], 'n' => number_format($totals['profit_products']),
                    ]) }}
                </p>
            @endif
        @endif
    </div>

    <div class="flex gap-2 border-b border-slate-200 dark:border-slate-700" role="tablist">
        @foreach (['stock' => __('All stock'), 'low' => __('Low stock alerts'), 'expiry' => __('Expiry alerts')] as $key => $label)
            <button type="button" role="tab" wire:click="$set('tab', '{{ $key }}')" @class(['-mb-px border-b-2 px-4 py-3 text-sm font-medium', 'border-brand-600 text-brand-700 dark:text-brand-100' => $tab === $key, 'border-transparent text-slate-500' => $tab !== $key])>{{ $label }}</button>
        @endforeach
    </div>

    @if ($tab === 'stock')
        <div class="grid gap-3 md:grid-cols-4">
            <div class="md:col-span-2"><x-ui.search wire:model.live.debounce.300ms="search" :placeholder="__('Name or SKU')" /></div>
            <select wire:model.live="category" class="form-input" aria-label="{{ __('Category') }}"><option value="">{{ __('All categories') }}</option>@foreach ($categories as $c) <option value="{{ $c->uuid }}">{{ $c->name }}</option> @endforeach</select>
            <select wire:model.live="stock" class="form-input" aria-label="{{ __('Stock') }}"><option value="">{{ __('All products') }}</option><option value="in">{{ __('In stock') }}</option><option value="low">{{ __('At or below reorder level') }}</option><option value="out">{{ __('Out of stock') }}</option></select>
        </div>
        <x-ui.table data-stock-table>
            <x-slot:head>
                <th class="px-4 py-3">{{ __('Product') }}</th>
                <th class="px-4 py-3 text-right">{{ __('Quantity') }}</th>
                <th class="px-4 py-3 text-right">{{ __('Unit Buy Price') }}</th>
                <th class="px-4 py-3 text-right">{{ __('Total Buy Price') }}</th>
                <th class="px-4 py-3 text-right">{{ $inclusive ? __('Unit Sell Price (excl. VAT)') : __('Unit Sell Price') }}</th>
                <th class="px-4 py-3 text-right">{{ __('Total Sell Price') }}</th>
                <th class="px-4 py-3 text-right">{{ __('Expected Profit') }}</th>
                <th class="px-4 py-3">{{ __('Status') }}</th>
            </x-slot:head>
            @forelse ($products as $p)
                @php($v = $values[$p->id])
                @php($notSellable = Decimal::add($v['expired'], $v['unavailable'], 4))
                @php($low = Decimal::cmp((string) $p->on_hand, (string) $p->reorder_level) <= 0 && Decimal::isPositive((string) $p->reorder_level))
                <tr wire:key="st-{{ $p->id }}" data-product="{{ $p->sku }}" data-status="{{ $v['status'] }}" @class(['bg-red-50/70 dark:bg-red-900/20' => $v['status'] === 'loss'])>
                    <td class="min-w-48 px-4 py-3"><a href="{{ route('catalogue.products.show', $p->uuid) }}" class="font-medium text-brand-700 hover:underline dark:text-brand-100">{{ $p->name }}</a><p class="text-xs text-slate-500">{{ $p->sku }} · {{ __($p->category->name) }}</p></td>
                    <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums"><div>
                        <span @class(['font-semibold text-red-600' => $low])>{{ Decimal::trim($v['sellable']) }} {{ __($p->baseUnit->name) }}</span>
                        @if ($low)<span class="block text-xs font-normal text-red-600">{{ __('Reorder level: :q', ['q' => Decimal::trim($p->reorder_level)]) }}</span>@endif
                        @if (! Decimal::isZero($notSellable))
                            <span class="block text-xs font-normal text-amber-700 dark:text-amber-300" data-not-sellable>{{ __('On hand: :q', ['q' => Decimal::trim((string) $p->on_hand)]) }}@if (! Decimal::isZero($v['expired'])) · {{ __('expired: :q', ['q' => Decimal::trim($v['expired'])]) }}@endif @if (! Decimal::isZero($v['unavailable'])) · {{ __('quarantine: :q', ['q' => Decimal::trim($v['unavailable'])]) }}@endif</span>
                        @endif
                    </div></td>
                    <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums" data-unit-buy>{{ $v['cost_missing'] ? __('N/A') : Decimal::format($v['average_cost']) }}</td>
                    <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums" data-buy>{{ $v['buying_value'] === null ? __('N/A') : Decimal::format($v['buying_value']) }}</td>
                    <td class="px-4 py-3 text-right tabular-nums" data-unit-sell><div>
                        @if ($v['unit_sell_ex_vat'] === null){{ __('N/A') }}@else<span class="whitespace-nowrap">{{ Decimal::format($v['unit_sell_ex_vat']) }}</span>
                            @if ($inclusive && $v['unit_sell_ex_vat'] !== null)<span class="block min-w-28 text-xs text-slate-500">{{ __('Shelf price :price incl. VAT', ['price' => Decimal::format($v['price_per_base'])]) }}</span>@endif
                        @endif
                    </div></td>
                    <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums" data-sales>{{ $v['sales_value'] === null ? __('N/A') : Decimal::format($v['sales_value']) }}</td>
                    <td @class(['whitespace-nowrap px-4 py-3 text-right tabular-nums', 'font-semibold text-red-600 dark:text-red-400' => $v['status'] === 'loss']) data-profit>{{ $v['profit'] === null ? __('N/A') : Decimal::format($v['profit']) }}</td>
                    <td class="px-4 py-3" data-status-label>@include('livewire.inventory.partials.profit-status', ['status' => $v['status']])</td>
                </tr>
            @empty
                <x-ui.empty-row colspan="8">{{ __('No products match.') }}</x-ui.empty-row>
            @endforelse
            @if ($products->total() > 0 && $totals === null)
                <tr class="bg-slate-50 dark:bg-slate-800"><td colspan="8" class="px-4 py-3 text-center text-sm text-slate-500">{{ __('Calculating totals for every matching product…') }}</td></tr>
            @elseif ($products->total() > 0)
                @php($totalStatus = Decimal::isNegative($totals['profit']) ? 'loss' : (Decimal::isPositive($totals['profit']) ? 'profit' : 'break_even'))
                <tr class="bg-slate-50 font-semibold dark:bg-slate-800" data-grand-total>
                    <td class="px-4 py-3">{{ __('Totals') }}<p class="text-xs font-normal text-slate-500">{{ __('All :n matching products (all pages)', ['n' => number_format($totals['products'])]) }}</p></td>
                    <td class="px-4 py-3" data-stack-hide></td><td class="px-4 py-3" data-stack-hide></td>
                    <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ Decimal::format($totals['buying_value']) }}</td>
                    <td class="px-4 py-3" data-stack-hide></td>
                    <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ Decimal::format($totals['sales_value']) }}</td>
                    <td @class(['whitespace-nowrap px-4 py-3 text-right tabular-nums', 'text-red-600 dark:text-red-400' => Decimal::isNegative($totals['profit'])])>{{ Decimal::format($totals['profit']) }}</td>
                    <td class="px-4 py-3">@include('livewire.inventory.partials.profit-status', ['status' => $totalStatus])</td>
                </tr>
            @endif
        </x-ui.table>
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Expected profit is calculated using current selling prices before operating expenses.') }}@if ($inclusive) {{ __('Selling prices include VAT; the sell prices and totals above are shown without VAT.') }}@endif</p>
        <div>{{ $products->links() }}</div>
    @elseif ($tab === 'low')
        <x-ui.table>
            <x-slot:head><th class="px-4 py-3">{{ __('Product') }}</th><th class="px-4 py-3 text-right">{{ __('On hand') }}</th><th class="px-4 py-3 text-right">{{ __('Minimum') }}</th><th class="px-4 py-3 text-right">{{ __('Reorder level') }}</th><th class="px-4 py-3">{{ __('Alert') }}</th></x-slot:head>
            @forelse ($lowStock as $p)
                <tr><td class="px-4 py-3 font-medium">{{ $p->name }}</td><td class="px-4 py-3 text-right tabular-nums">{{ Decimal::trim((string) $p->on_hand) }} {{ __($p->baseUnit->name) }}</td><td class="px-4 py-3 text-right">{{ Decimal::trim($p->min_stock_level) }}</td><td class="px-4 py-3 text-right">{{ Decimal::trim($p->reorder_level) }}</td><td class="px-4 py-3">@if ($p->critical)<x-ui.badge color="red">{{ __('Below minimum') }}</x-ui.badge>@else<x-ui.badge color="amber">{{ __('Reorder') }}</x-ui.badge>@endif</td></tr>
            @empty
                <x-ui.empty-row colspan="5">{{ __('No low-stock alerts.') }}</x-ui.empty-row>
            @endforelse
        </x-ui.table>
        @if ($lowStockCount > $lowStock->count())<p class="text-xs text-slate-500">{{ __('Showing the first :shown of :total. Download PDF for the full list.', ['shown' => $lowStock->count(), 'total' => number_format($lowStockCount)]) }}</p>@endif
    @else
        <x-ui.table>
            <x-slot:head><th class="px-4 py-3">{{ __('Product') }}</th><th class="px-4 py-3">{{ __('Batch') }}</th><th class="px-4 py-3">{{ __('Location') }}</th><th class="px-4 py-3">{{ __('Expiry') }}</th><th class="px-4 py-3 text-right">{{ __('Quantity') }}</th></x-slot:head>
            @forelse ($expiring as $e)
                @php($expires = \Illuminate\Support\Carbon::parse($e->expires_on))
                <tr><td class="px-4 py-3 font-medium">{{ $e->product->name }}</td><td class="px-4 py-3 font-mono text-xs">{{ $e->batch_number }}</td><td class="px-4 py-3">{{ $e->location->name }}</td>
                    <td class="px-4 py-3">{{ $expires->format('d/m/Y') }} @if ($expires->lt(today()))<x-ui.badge color="red">{{ __('Expired') }}</x-ui.badge>@else<x-ui.badge color="amber">{{ trans_choice(':count day|:count days', (int) today()->diffInDays($expires)) }}</x-ui.badge>@endif</td>
                    <td class="px-4 py-3 text-right tabular-nums">{{ Decimal::trim((string) $e->quantity) }} {{ __($e->product->baseUnit->name) }}</td></tr>
            @empty
                <x-ui.empty-row colspan="5">{{ __('No expiry alerts.') }}</x-ui.empty-row>
            @endforelse
        </x-ui.table>
        @if ($expiringCount > $expiring->count())<p class="text-xs text-slate-500">{{ __('Showing the first :shown of :total. Download PDF for the full list.', ['shown' => $expiring->count(), 'total' => number_format($expiringCount)]) }}</p>@endif
    @endif
</div>
