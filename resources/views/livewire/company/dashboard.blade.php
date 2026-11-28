@use('App\Support\Decimal')
@php
    $money = fn ($v) => $currency.' '.Decimal::format((string) $v);
    $periods = ['today' => __('Today'), 'yesterday' => __('Yesterday'), 'last_7_days' => __('Last 7 days'), 'this_month' => __('This month'), 'custom' => __('Custom')];
    [$pFrom, $pTo] = [$data['period']['from'], $data['period']['to']];
    $s = $data['sales'] ?? null;
    $inv = $data['inventory'] ?? null;
    $po = $data['purchases'] ?? null;
    $kpi = 'card min-w-0 p-4';
    $kLabel = 'text-xs font-medium uppercase tracking-wide text-slate-500 dark:text-slate-400';
    $kValue = 'mt-1 truncate text-lg font-semibold tabular-nums sm:text-xl';
    $kHint = 'mt-1 text-xs text-slate-500 dark:text-slate-400';
@endphp
<div class="space-y-5" data-dashboard>
    {{-- Filters: one row above everything --}}
    <section class="card space-y-3 p-4" data-dashboard-filters>
        <div class="flex flex-wrap items-center gap-2">
            <div class="flex flex-wrap gap-1 rounded-xl bg-slate-100 p-1 dark:bg-slate-800" role="group" aria-label="{{ __('Period') }}">
                @foreach ($periods as $key => $label)
                    <button type="button" wire:click="$set('period', '{{ $key }}')" data-period="{{ $key }}" aria-pressed="{{ $period === $key ? 'true' : 'false' }}"
                        @class(['min-h-9 rounded-lg px-3 text-sm font-medium', 'bg-white text-slate-900 shadow-sm dark:bg-slate-700 dark:text-white' => $period === $key, 'text-slate-600 hover:text-slate-900 dark:text-slate-300' => $period !== $key])>{{ $label }}</button>
                @endforeach
            </div>
            @if ($multiBranch)
                <select wire:model.live="scope" class="form-input w-auto min-w-0" aria-label="{{ __('Branches') }}" data-scope>
                    <option value="branch">{{ __('Current branch') }}</option>
                    <option value="all">{{ __('All my branches') }}</option>
                </select>
            @endif
            <button type="button" wire:click="refreshData" wire:loading.attr="disabled" class="btn btn-secondary ml-auto" data-refresh>
                <span wire:loading.remove wire:target="refreshData">{{ __('Refresh') }}</span><span wire:loading wire:target="refreshData">{{ __('Refreshing…') }}</span>
            </button>
        </div>
        @if ($period === 'custom')
            <div class="grid gap-3 sm:grid-cols-2 sm:max-w-md">
                <x-ui.field :label="__('From')" for="dash-from"><input id="dash-from" type="date" wire:model.live="from" class="form-input" max="{{ now($timezone)->toDateString() }}"></x-ui.field>
                <x-ui.field :label="__('To')" for="dash-to"><input id="dash-to" type="date" wire:model.live="to" class="form-input" max="{{ now($timezone)->toDateString() }}"></x-ui.field>
            </div>
        @endif
        @error('range') <p class="form-error" role="alert">{{ $message }}</p> @enderror
        <p class="text-xs text-slate-500 dark:text-slate-400" data-period-label>
            {{ $branchName }} · {{ $pFrom->isSameDay($pTo) ? $pFrom->translatedFormat('j M Y') : $pFrom->translatedFormat('j M Y').' – '.$pTo->translatedFormat('j M Y') }}
            · {{ __('Updated :time (:tz)', ['time' => now($timezone)->format('H:i'), 'tz' => $timezone]) }}
        </p>
    </section>

    <div wire:loading.class="opacity-60 pointer-events-none" wire:target="period,scope,from,to,refreshData" class="space-y-5 transition-opacity">
        {{-- KPIs --}}
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4" data-kpis>
            @if ($s)
                <div class="{{ $kpi }}" data-kpi="total-sales"><p class="{{ $kLabel }}">{{ __('Total sales') }}</p><p class="{{ $kValue }}">{{ $money($s['gross_sales']) }}</p>
                    <p class="{{ $kHint }}">{{ __('Net after refunds: :v', ['v' => Decimal::format($s['net_sales'])]) }}</p></div>
                <div class="{{ $kpi }}" data-kpi="sales-count"><p class="{{ $kLabel }}">{{ __('Completed sales') }}</p><p class="{{ $kValue }}">{{ number_format($s['transactions']) }}</p>
                    <p class="{{ $kHint }}">{{ __(':n returns', ['n' => $s['returns']]) }}</p></div>
                @if ($can['financial'])
                    <div class="{{ $kpi }}" data-kpi="gross-profit"><p class="{{ $kLabel }}">{{ __('Gross profit') }}</p>
                        @if ($s['cost_known'])
                            <p class="{{ $kValue }}">{{ $money($s['gross_profit']) }}</p>
                            <p class="{{ $kHint }}">{{ $s['uncosted'] > 0 ? __(':n sales have no recorded cost', ['n' => $s['uncosted']]) : (($s['offline_posted'] ?? 0) > 0 ? __('Includes :n offline sales costed when recorded', ['n' => $s['offline_posted']]) : __('From cost recorded at sale')) }}</p>
                        @else
                            <p class="{{ $kValue }} text-slate-400" data-unavailable>{{ __('Not available') }}</p><p class="{{ $kHint }}">{{ __('These sales have no recorded cost.') }}</p>
                        @endif
                    </div>
                    <div class="{{ $kpi }}" data-kpi="margin"><p class="{{ $kLabel }}">{{ __('Gross margin') }}</p>
                        <p @class([$kValue, 'text-slate-400' => ! $s['cost_known'] || $s['margin'] === null])>{{ $s['cost_known'] && $s['margin'] !== null ? $s['margin'].'%' : __('Not available') }}</p>
                        <p class="{{ $kHint }}">{{ __('Of net revenue excl. tax') }}</p></div>
                @endif
            @endif
            <div class="{{ $kpi }}" data-kpi="expenses"><p class="{{ $kLabel }}">{{ __('Expenses') }}</p><p class="{{ $kValue }} text-slate-400" data-unavailable>{{ __('Not available') }}</p>
                <p class="{{ $kHint }}">{{ __('Expenses are not recorded yet.') }}</p></div>
            @if ($inv)
                <div class="{{ $kpi }}" data-kpi="valuation"><p class="{{ $kLabel }}">{{ __('Stock value (at cost)') }}</p><p class="{{ $kValue }}">{{ $money($inv['valuation']) }}</p>
                    <p class="{{ $kHint }}">{{ __(':n active products', ['n' => number_format($inv['active_products'])]) }}</p></div>
                <a href="{{ route('inventory.stock') }}" class="{{ $kpi }} hover:ring-2 hover:ring-amber-300" data-kpi="low-stock"><p class="{{ $kLabel }}">{{ __('Low stock') }}</p>
                    <p @class([$kValue, 'text-amber-700 dark:text-amber-300' => $inv['low_stock'] > 0])>{{ number_format($inv['low_stock']) }}</p><p class="{{ $kHint }}">{{ __('At or below reorder level') }}</p></a>
                <a href="{{ route('inventory.stock') }}" class="{{ $kpi }} hover:ring-2 hover:ring-red-300" data-kpi="out-of-stock"><p class="{{ $kLabel }}">{{ __('Out of stock') }}</p>
                    <p @class([$kValue, 'text-red-700 dark:text-red-300' => $inv['out_of_stock'] > 0])>{{ number_format($inv['out_of_stock']) }}</p><p class="{{ $kHint }}">{{ __('Active products with none left') }}</p></a>
            @endif
            @if ($po)
                <a href="{{ route('purchasing.orders.index') }}" class="{{ $kpi }} hover:ring-2 hover:ring-brand-300" data-kpi="purchases"><p class="{{ $kLabel }}">{{ __('Purchases ordered') }}</p><p class="{{ $kValue }}">{{ $money($po['ordered']['total']) }}</p>
                    <p class="{{ $kHint }}">{{ __(':n orders in period', ['n' => $po['ordered']['count']]) }}</p></a>
                <a href="{{ route('purchasing.orders.index') }}" class="{{ $kpi }} hover:ring-2 hover:ring-brand-300" data-kpi="to-receive"><p class="{{ $kLabel }}">{{ __('Pending receiving') }}</p><p class="{{ $kValue }}">{{ number_format($po['to_receive']['count']) }}</p>
                    <p class="{{ $kHint }}">{{ __('Approved orders worth :v', ['v' => Decimal::format($po['to_receive']['total'])]) }}</p></a>
            @endif
        </div>

        @if ($s)
            {{-- Sales chart + payments --}}
            <div class="grid gap-4 lg:grid-cols-3">
                @php($series = $s['series'])
                @php($max = collect($series)->max(fn ($p) => (float) $p['total']) ?: 0)
                @php($n = count($series))
                @php($chartTitle = $pFrom->diffInDays($pTo) > 62 ? __('Sales per month') : __('Sales per day'))
                <section class="card min-w-0 lg:col-span-2" data-sales-chart>
                    <div class="mb-3 flex items-baseline justify-between gap-3">
                        <h3 class="font-semibold">{{ $chartTitle }}</h3>
                        <span class="text-xs text-slate-500">{{ $currency }}</span>
                    </div>
                    @if ($max <= 0)
                        <div class="grid h-48 place-items-center rounded-xl border border-dashed border-slate-200 text-center text-sm text-slate-500 dark:border-slate-700" data-empty="sales">
                            <div><p>{{ __('No sales in this period.') }}</p>@can('pos.access')<a href="{{ route('pos') }}" class="mt-2 inline-block font-medium text-brand-700 hover:underline dark:text-brand-300">{{ __('Open POS') }}</a>@endcan</div>
                        </div>
                    @else
                        <div class="flex gap-2">
                            <div class="flex h-48 shrink-0 flex-col justify-between text-right text-[11px] tabular-nums text-slate-400" aria-hidden="true">
                                <span>{{ Decimal::format((string) $max, 0) }}</span><span>{{ Decimal::format((string) ($max / 2), 0) }}</span><span>0</span>
                            </div>
                            <div class="relative h-48 min-w-0 flex-1">
                                <div class="pointer-events-none absolute inset-0 flex flex-col justify-between" aria-hidden="true">
                                    <div class="border-t border-slate-100 dark:border-slate-800"></div><div class="border-t border-slate-100 dark:border-slate-800"></div><div class="border-t border-slate-300 dark:border-slate-600"></div>
                                </div>
                                <div class="relative flex h-full items-end" role="img" aria-label="{{ $chartTitle }}">
                                    @foreach ($series as $i => $p)
                                        @php($h = $max > 0 ? round(((float) $p['total'] / $max) * 100, 2) : 0)
                                        <div class="group relative flex h-full min-w-0 flex-1 items-end justify-center px-px" data-bar="{{ $p['date'] }}" tabindex="0">
                                            <div class="w-full max-w-8 rounded-t bg-brand-600 group-hover:bg-brand-700 group-focus:bg-brand-700 dark:bg-brand-400 dark:group-hover:bg-brand-300" style="height: {{ $p['count'] > 0 ? max($h, 1) : 0 }}%"></div>
                                            <div class="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 hidden -translate-x-1/2 whitespace-nowrap rounded-lg bg-slate-900 px-2 py-1 text-xs text-white shadow group-hover:block group-focus:block dark:bg-slate-100 dark:text-slate-900">
                                                {{ $p['label'] }} · {{ $money($p['total']) }} · {{ trans_choice(':n sale|:n sales', $p['count'], ['n' => $p['count']]) }}
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                        <div class="ml-10 mt-1 flex justify-between text-[11px] text-slate-400" aria-hidden="true">
                            <span>{{ $series[0]['label'] }}</span>@if ($n > 2)<span>{{ $series[intdiv($n, 2)]['label'] }}</span>@endif @if ($n > 1)<span>{{ $series[$n - 1]['label'] }}</span>@endif
                        </div>
                        <details class="mt-3 text-sm">
                            <summary class="cursor-pointer text-xs text-slate-500">{{ __('Show as table') }}</summary>
                            <table class="mt-2 w-full text-sm"><tbody>
                                @foreach ($series as $p)<tr class="border-b border-slate-100 last:border-0 dark:border-slate-700"><td class="py-1">{{ $p['label'] }}</td><td class="py-1 text-right text-slate-500">{{ $p['count'] }}</td><td class="py-1 text-right tabular-nums">{{ Decimal::format($p['total']) }}</td></tr>@endforeach
                            </tbody></table>
                        </details>
                    @endif
                </section>

                <section class="card min-w-0" data-payments>
                    <h3 class="mb-3 font-semibold">{{ __('Payments received') }}</h3>
                    @php($payTotal = collect($s['by_payment'])->sum(fn ($r) => (float) $r->total))
                    @forelse ($s['by_payment'] as $row)
                        <div class="py-2">
                            <div class="flex justify-between gap-3 text-sm"><span class="truncate">{{ __($row->label) }}</span><span class="font-medium tabular-nums">{{ Decimal::format((string) $row->total) }}</span></div>
                            <div class="mt-1 h-1.5 rounded-full bg-slate-100 dark:bg-slate-800"><div class="h-1.5 rounded-full bg-brand-600 dark:bg-brand-400" style="width: {{ $payTotal > 0 ? round((float) $row->total / $payTotal * 100, 1) : 0 }}%"></div></div>
                            <p class="mt-0.5 text-xs text-slate-500">{{ trans_choice(':n payment|:n payments', $row->payments, ['n' => $row->payments]) }}</p>
                        </div>
                    @empty
                        <p class="py-6 text-center text-sm text-slate-500">{{ __('No payments in this period.') }}</p>
                    @endforelse
                    <dl class="mt-3 space-y-1 border-t border-slate-100 pt-3 text-sm dark:border-slate-700">
                        <div class="flex justify-between"><dt class="text-slate-500">{{ __('Refunds') }}</dt><dd class="tabular-nums">{{ Decimal::format($s['refunds']) }}</dd></div>
                        <div class="flex justify-between"><dt class="text-slate-500">{{ __('Discounts given') }}</dt><dd class="tabular-nums">{{ Decimal::format($s['discounts']) }}</dd></div>
                        <div class="flex justify-between"><dt class="text-slate-500">{{ __('Tax collected') }}</dt><dd class="tabular-nums">{{ Decimal::format($s['tax']) }}</dd></div>
                    </dl>
                </section>
            </div>

            {{-- Top products + recent sales --}}
            <div class="grid gap-4 lg:grid-cols-2">
                <section class="card min-w-0" data-top-products>
                    <div class="mb-3 flex items-center justify-between"><h3 class="font-semibold">{{ __('Top 5 products') }}</h3><a href="{{ route('sales.reports', ['from' => $pFrom->toDateString(), 'to' => $pTo->toDateString()]) }}" class="text-sm text-brand-700 hover:underline dark:text-brand-300">{{ __('Sales reports') }}</a></div>
                    @forelse ($s['top_products'] as $i => $row)
                        <div class="flex items-center gap-3 border-b border-slate-100 py-2 text-sm last:border-0 dark:border-slate-700">
                            <span class="grid size-6 shrink-0 place-items-center rounded-full bg-slate-100 text-xs font-semibold dark:bg-slate-800">{{ $i + 1 }}</span>
                            <span class="min-w-0 flex-1 truncate">{{ $row->label }}</span>
                            <span class="shrink-0 text-xs text-slate-500">{{ Decimal::trim(Decimal::round((string) $row->qty, 4)) }}</span>
                            <span class="w-24 shrink-0 text-right font-medium tabular-nums">{{ Decimal::format((string) $row->total) }}</span>
                        </div>
                    @empty
                        <p class="py-6 text-center text-sm text-slate-500">{{ __('No products sold in this period.') }}</p>
                    @endforelse
                </section>

                <section class="card min-w-0" data-recent-sales>
                    <div class="mb-3 flex items-center justify-between"><h3 class="font-semibold">{{ __('Recent sales') }}</h3><a href="{{ route('sales.index') }}" class="text-sm text-brand-700 hover:underline dark:text-brand-300">{{ __('All sales') }}</a></div>
                    @forelse ($s['recent'] as $sale)
                        @php($returned = (float) ($sale->returned_total ?? 0))
                        <a href="{{ route('sales.show', $sale) }}" class="flex items-center gap-3 border-b border-slate-100 py-2 text-sm last:border-0 hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800/50">
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-medium">{{ $sale->sale_number }}</p>
                                <p class="truncate text-xs text-slate-500">{{ $sale->cashier?->name }} · {{ $sale->branch?->name }} · {{ $sale->sold_at->timezone($timezone)->format('H:i') }}</p>
                            </div>
                            <div class="shrink-0 text-right">
                                <p class="font-medium tabular-nums">{{ Decimal::format((string) $sale->total) }}</p>
                                @if ($returned >= (float) $sale->total && $returned > 0)<x-ui.badge color="red">{{ __('Returned') }}</x-ui.badge>
                                @elseif ($returned > 0)<x-ui.badge color="amber">{{ __('Partly returned') }}</x-ui.badge>
                                @else<x-ui.badge color="green">{{ __('Completed') }}</x-ui.badge>@endif
                            </div>
                        </a>
                    @empty
                        <p class="py-6 text-center text-sm text-slate-500">{{ __('No sales in this period.') }}</p>
                    @endforelse
                </section>
            </div>
        @endif

        @if ($inv)
            @php($types = $inv['movements_by_type'])
            <div class="grid gap-4 lg:grid-cols-3" data-inventory>
                <section class="card min-w-0">
                    <h3 class="mb-3 font-semibold">{{ __('Stock in this period') }}</h3>
                    <dl class="space-y-2 text-sm">
                        @foreach (['goods_receipt' => __('Goods received'), 'opening_stock' => __('Opening stock'), 'stock_in' => __('Additional stock in'), 'sale_return' => __('Customer returns'), 'sale' => __('Sold'), 'adjustment_in' => __('Adjustments in'), 'adjustment_out' => __('Adjustments out')] as $type => $label)
                            <div class="flex justify-between gap-3" data-movement-type="{{ $type }}">
                                <dt class="text-slate-500">{{ $label }}</dt>
                                <dd class="text-right tabular-nums">{{ $types[$type]['qty'] ?? '0' }} <span class="text-xs text-slate-400">· {{ __(':n moves', ['n' => $types[$type]['moves'] ?? 0]) }}</span></dd>
                            </div>
                        @endforeach
                    </dl>
                    <p class="mt-3 border-t border-slate-100 pt-3 text-xs text-slate-500 dark:border-slate-700">{{ __('Total on hand: :q units (base units) across :b branch(es).', ['q' => $inv['quantity'], 'b' => $inv['branch_count']]) }}</p>
                </section>

                <section class="card min-w-0" data-by-location>
                    <div class="mb-3 flex items-center justify-between"><h3 class="font-semibold">{{ __('Stock by location') }}</h3><a href="{{ route('inventory.stock') }}" class="text-sm text-brand-700 hover:underline dark:text-brand-300">{{ __('Stock') }}</a></div>
                    @forelse ($inv['by_location'] as $loc)
                        <div class="flex items-center justify-between gap-3 border-b border-slate-100 py-2 text-sm last:border-0 dark:border-slate-700">
                            <div class="min-w-0"><p class="truncate">{{ __($loc->location) }}</p><p class="truncate text-xs text-slate-500">{{ $loc->branch }} · {{ __(':n products', ['n' => $loc->products]) }}</p></div>
                            <span class="shrink-0 font-medium tabular-nums">{{ Decimal::format((string) $loc->value) }}</span>
                        </div>
                    @empty
                        <div class="py-6 text-center text-sm text-slate-500"><p>{{ __('No stock recorded yet.') }}</p>
                            @can('inventory.opening.manage')<a href="{{ route('inventory.opening-stock.create') }}" class="mt-2 inline-block font-medium text-brand-700 hover:underline dark:text-brand-300">{{ __('Enter opening stock') }}</a>@endcan</div>
                    @endforelse
                </section>

                <section class="card min-w-0" data-recent-movements>
                    <div class="mb-3 flex items-center justify-between"><h3 class="font-semibold">{{ __('Recent stock movements') }}</h3><a href="{{ route('inventory.movements') }}" class="text-sm text-brand-700 hover:underline dark:text-brand-300">{{ __('All') }}</a></div>
                    @forelse ($inv['recent_movements'] as $m)
                        <div class="flex items-center justify-between gap-3 border-b border-slate-100 py-2 text-sm last:border-0 dark:border-slate-700">
                            <div class="min-w-0"><p class="truncate">{{ $m->product?->name }}</p><p class="truncate text-xs text-slate-500">{{ __($m->type->label()) }} · {{ __($m->location?->name ?? '') }} · {{ $m->occurred_at->timezone($timezone)->format('d M H:i') }}</p></div>
                            <span @class(['shrink-0 font-medium tabular-nums', 'text-brand-700 dark:text-brand-300' => (float) $m->quantity > 0, 'text-red-700 dark:text-red-300' => (float) $m->quantity < 0])>{{ (float) $m->quantity > 0 ? '+' : '' }}{{ Decimal::trim($m->quantity) }}</span>
                        </div>
                    @empty
                        <p class="py-6 text-center text-sm text-slate-500">{{ __('No stock movements in this period.') }}</p>
                    @endforelse
                </section>
            </div>
        @endif

        @if ($po)
            <div class="grid gap-4 lg:grid-cols-2" data-purchases>
                <section class="card min-w-0">
                    <div class="mb-3 flex items-center justify-between"><h3 class="font-semibold">{{ __('Orders needing action') }}</h3><a href="{{ route('purchasing.orders.index') }}" class="text-sm text-brand-700 hover:underline dark:text-brand-300">{{ __('Purchase orders') }}</a></div>
                    <div class="mb-3 grid grid-cols-2 gap-2 text-sm">
                        <div class="rounded-lg bg-slate-50 p-2 dark:bg-slate-800/60"><p class="text-xs text-slate-500">{{ __('Awaiting approval') }}</p><p class="font-semibold tabular-nums">{{ $po['awaiting_approval']['count'] }} · {{ Decimal::format($po['awaiting_approval']['total']) }}</p></div>
                        <div class="rounded-lg bg-slate-50 p-2 dark:bg-slate-800/60"><p class="text-xs text-slate-500">{{ __('Awaiting receiving') }}</p><p class="font-semibold tabular-nums">{{ $po['to_receive']['count'] }} · {{ Decimal::format($po['to_receive']['total']) }}</p></div>
                    </div>
                    @forelse ($po['pending_orders'] as $o)
                        <a href="{{ route('purchasing.orders.show', $o) }}" class="flex items-center justify-between gap-3 border-b border-slate-100 py-2 text-sm last:border-0 hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800/50">
                            <div class="min-w-0"><p class="truncate font-medium">{{ $o->reference }}</p><p class="truncate text-xs text-slate-500">{{ $o->supplier?->name }} · {{ $o->order_date->format('d M') }}</p></div>
                            <div class="shrink-0 text-right"><p class="tabular-nums">{{ Decimal::format((string) $o->total) }}</p><x-ui.status :status="$o->status" /></div>
                        </a>
                    @empty
                        <div class="py-6 text-center text-sm text-slate-500"><p>{{ __('No open purchase orders.') }}</p>
                            @can('purchases.create')<a href="{{ route('purchasing.orders.create') }}" class="mt-2 inline-block font-medium text-brand-700 hover:underline dark:text-brand-300">{{ __('Create purchase') }}</a>@endcan</div>
                    @endforelse
                </section>

                <section class="card min-w-0" data-recent-receipts>
                    <div class="mb-3 flex items-center justify-between"><h3 class="font-semibold">{{ __('Goods received in period') }}</h3><a href="{{ route('purchasing.receipts.index') }}" class="text-sm text-brand-700 hover:underline dark:text-brand-300">{{ __('Receipts') }}</a></div>
                    <p class="mb-3 text-sm"><span class="font-semibold tabular-nums">{{ $money($po['received']['total']) }}</span> <span class="text-slate-500">· {{ __(':n receipts posted', ['n' => $po['received']['count']]) }}</span></p>
                    @forelse ($po['recent_receipts'] as $r)
                        <a href="{{ route('purchasing.receipts.show', $r) }}" class="flex items-center justify-between gap-3 border-b border-slate-100 py-2 text-sm last:border-0 hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800/50">
                            <div class="min-w-0"><p class="truncate font-medium">{{ $r->reference }}</p><p class="truncate text-xs text-slate-500">{{ $r->supplier?->name }} · {{ $r->branch?->name }}</p></div>
                            <span class="shrink-0 tabular-nums">{{ Decimal::format((string) $r->total) }}</span>
                        </a>
                    @empty
                        <p class="py-6 text-center text-sm text-slate-500">{{ __('No goods received in this period.') }}</p>
                    @endforelse
                </section>
            </div>
        @endif

        {{-- What is not tracked + definitions --}}
        <section class="card text-sm" data-definitions>
            <h3 class="mb-2 font-semibold">{{ __('How these figures are calculated') }}</h3>
            <ul class="list-disc space-y-1 pl-5 text-slate-600 dark:text-slate-300">
                <li>{{ __('Total sales: all completed sales in the period, including tax, after discounts. Cash change is not counted.') }}</li>
                <li>{{ __('Refunds: money returned to customers for returns processed in the period. Net sales = total sales minus refunds.') }}</li>
                <li>{{ __('Voids: sales cannot be voided; a mistake is corrected with a return, so every sale shown is completed.') }}</li>
                @if ($can['financial'])<li>{{ __('Gross profit: net revenue excluding tax minus the cost recorded on each sale at the time it was sold (less the cost of returned goods).') }}</li>@endif
                <li>{{ __('Stock value: quantity on hand × weighted-average buying cost per branch. It is not the selling value.') }}</li>
                <li data-unavailable>{{ __('Expenses, net profit and supplier balances are not available: expenses and supplier payments are not recorded in ShopPilot yet.') }}</li>
            </ul>
        </section>
    </div>
</div>
