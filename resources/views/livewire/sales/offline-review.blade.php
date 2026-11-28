@use('App\Support\Decimal')
@use('App\Models\PosOfflineSubmission')
@php
    $badge = fn ($s) => match ($s) {
        PosOfflineSubmission::SYNCED => ['green', __('Recorded')],
        PosOfflineSubmission::NEEDS_REVIEW => ['amber', __('Needs review')],
        PosOfflineSubmission::REJECTED => ['red', __('Rejected')],
        PosOfflineSubmission::CLOSED => ['slate', __('Closed')],
        default => ['blue', __('Processing')],
    };
    $outcomes = ['refunded' => __('Cash refunded to the customer (goods returned)'), 'cash_retained' => __('Cash kept: hand in as unposted offline cash')];
@endphp
<div class="space-y-4" data-offline-review>
    <x-ui.page-header :title="__('Offline sales review')" :description="__('Offline sales the server could not record by itself. What the customer was charged is never changed here.')" />
    @include('components.ui.flash')

    <div class="flex flex-wrap gap-1 rounded-xl bg-slate-100 p-1 dark:bg-slate-800" role="group" aria-label="{{ __('Status') }}">
        @foreach (['open' => [__('Needs action'), ($counts[PosOfflineSubmission::NEEDS_REVIEW] ?? 0) + ($counts[PosOfflineSubmission::REJECTED] ?? 0)], 'synced' => [__('Recorded'), $counts[PosOfflineSubmission::SYNCED] ?? 0], 'closed' => [__('Closed'), $counts[PosOfflineSubmission::CLOSED] ?? 0], 'all' => [__('All'), $counts->sum()]] as $key => [$label, $n])
            <button type="button" wire:click="$set('status', '{{ $key }}')" data-filter="{{ $key }}" aria-pressed="{{ $status === $key ? 'true' : 'false' }}"
                @class(['min-h-10 rounded-lg px-3 text-sm font-medium', 'bg-white shadow-sm dark:bg-slate-700' => $status === $key, 'text-slate-600 dark:text-slate-300' => $status !== $key])>{{ $label }} ({{ $n }})</button>
        @endforeach
    </div>

    @if ($unposted->n > 0)
        <p class="rounded-xl bg-slate-100 px-4 py-3 text-sm dark:bg-slate-800" data-unposted-cash>
            {{ trans_choice(':n closed offline sale kept its cash without a sale record: :amount to reconcile with the cash handed in.|:n closed offline sales kept their cash without a sale record: :amount to reconcile with the cash handed in.', $unposted->n, ['n' => $unposted->n, 'amount' => $currency.' '.Decimal::format((string) $unposted->amount)]) }}
        </p>
    @endif
    <div class="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        <section class="card min-w-0 p-0" data-review-list>
            @forelse ($rows as $row)
                @php([$tone, $label] = $badge($row->status))
                <button type="button" wire:click="select('{{ $row->uuid }}')" data-review-row="{{ $row->local_ref }}"
                    @class(['flex w-full items-start justify-between gap-3 border-b border-slate-100 px-4 py-3 text-left last:border-0 hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800/50', 'bg-brand-50/60 dark:bg-brand-900/20' => $sub?->id === $row->id])>
                    <span class="min-w-0">
                        <span class="block font-medium">{{ $row->local_ref }}</span>
                        <span class="block truncate text-xs text-slate-500">{{ $row->transacted_at?->timezone($this->company()->timezone)->format('d M Y H:i') }} · {{ $row->cashier?->name }} · {{ $row->device?->name }}</span>
                        @if ($row->reasons)<span class="block truncate text-xs text-slate-500">{{ collect($row->reasons)->pluck('code')->map(fn ($c) => str_replace('_', ' ', $c))->join(', ') }}</span>@endif
                    </span>
                    <span class="shrink-0 text-right"><span class="block font-semibold tabular-nums">{{ Decimal::format($row->total) }}</span><x-ui.badge :color="$tone">{{ $label }}</x-ui.badge></span>
                </button>
            @empty
                <p class="px-4 py-10 text-center text-sm text-slate-500" data-review-empty>{{ $status === 'open' ? __('No offline sales need action.') : __('Nothing here.') }}</p>
            @endforelse
            <div class="px-4 py-2">{{ $rows->links() }}</div>
        </section>

        <section class="min-w-0 space-y-4" data-review-detail>
            @if ($sub)
                @php([$tone, $label] = $badge($sub->status))
                @php($p = $sub->payload)
                <div class="card space-y-3">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-semibold">{{ $sub->local_ref }}</h2>
                            <p class="text-sm text-slate-500">{{ __('Offline receipt reference') }}</p>
                        </div>
                        <x-ui.badge :color="$tone">{{ $label }}</x-ui.badge>
                    </div>
                    <dl class="grid gap-2 text-sm sm:grid-cols-2">
                        <div><dt class="text-xs text-slate-500">{{ __('Cashier') }}</dt><dd>{{ $sub->cashier?->name ?? $p['cashier_name'] ?? '—' }}</dd></div>
                        <div><dt class="text-xs text-slate-500">{{ __('Register') }}</dt><dd>{{ $sub->device?->name }} · {{ $sub->branch?->name }}</dd></div>
                        <div><dt class="text-xs text-slate-500">{{ __('Sold at (till time)') }}</dt><dd>{{ $sub->transacted_at?->timezone($this->company()->timezone)->format('d M Y H:i') }}</dd></div>
                        <div><dt class="text-xs text-slate-500">{{ __('Received by the server') }}</dt><dd>{{ $sub->created_at->timezone($this->company()->timezone)->format('d M Y H:i') }} · {{ trans_choice(':n attempt|:n attempts', $sub->attempts, ['n' => $sub->attempts]) }}</dd></div>
                        @if ($sub->sale)<div><dt class="text-xs text-slate-500">{{ __('Recorded as') }}</dt><dd><a href="{{ route('sales.show', $sub->sale) }}" class="font-semibold text-brand-700 underline dark:text-brand-300" data-review-sale>{{ $sub->sale->sale_number }}</a></dd></div>@endif
                        @if ($sub->resolution)<div><dt class="text-xs text-slate-500">{{ __('Decision') }}</dt><dd>{{ $outcomes[$sub->resolution] ?? __(str_replace('_', ' ', ucfirst($sub->resolution))) }} · {{ $sub->resolver?->name }}</dd></div>@endif
                        <div><dt class="text-xs text-slate-500">{{ __('Record integrity') }}</dt><dd>@if ($sub->payloadIntact()){{ __('Unchanged since received') }}@else<span class="font-semibold text-red-700">{{ __('Changed!') }}</span>@endif</dd></div>
                    </dl>
                </div>

                @if ($sub->reasons)
                    <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-900/30 dark:text-amber-100" data-review-reasons>
                        <p class="font-semibold">{{ __('Why it was not recorded automatically') }}</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">@foreach ($sub->reasons as $r)<li data-reason="{{ $r['code'] }}">{{ $r['message'] }}</li>@endforeach</ul>
                    </div>
                @endif

                <x-ui.table>
                    <x-slot:head>
                        <th class="px-4 py-3">{{ __('Product') }}</th><th class="px-4 py-3 text-right">{{ __('Quantity') }}</th>
                        <th class="px-4 py-3 text-right">{{ __('Charged price') }}</th><th class="px-4 py-3 text-right">{{ __('Line total') }}</th><th class="px-4 py-3 text-right">{{ __('Stock now') }}</th>
                    </x-slot:head>
                    @foreach ($p['lines'] ?? [] as $i => $l)
                        @php($conflict = collect($sub->reasons ?? [])->first(fn ($r) => ($r['details']['line'] ?? null) === $i && $r['code'] === 'price_changed'))
                        <tr data-review-line="{{ $i }}">
                            <td class="px-4 py-2">{{ $l['name'] }}<span class="block text-xs text-slate-500">{{ $l['sku'] ?? '' }}</span></td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ Decimal::trim($l['quantity']) }} {{ __($l['unit_name'] ?? '') }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ Decimal::format($l['unit_price']) }}@if ($conflict)<span class="block text-xs text-amber-700">{{ __('server: :p', ['p' => Decimal::format($conflict['details']['server'])]) }}</span>@endif</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ Decimal::format($l['total']) }}@if (Decimal::isPositive($l['discount']))<span class="block text-xs text-slate-500">−{{ Decimal::format($l['discount']) }}</span>@endif</td>
                            <td class="px-4 py-2 text-right tabular-nums">@if (($stock[$l['product_id']] ?? null) !== null)<span @class(['text-red-700 font-semibold' => Decimal::cmp($stock[$l['product_id']], $l['quantity_base']) < 0])>{{ Decimal::trim($stock[$l['product_id']]) }}</span> <span class="text-xs text-slate-500">{{ __($unitNames[$l['product_id']] ?? '') }}</span>@else — @endif</td>
                        </tr>
                    @endforeach
                </x-ui.table>
                <div class="card grid gap-1 text-sm sm:grid-cols-2">
                    <p><span class="text-slate-500">{{ __('Total charged') }}:</span> <span class="font-semibold tabular-nums">{{ $currency }} {{ Decimal::format($p['totals']['total'] ?? $sub->total) }}</span></p>
                    <p><span class="text-slate-500">{{ __('Cash received / change') }}:</span> <span class="tabular-nums">{{ Decimal::format($p['payment']['tendered'] ?? '0') }} / {{ Decimal::format($p['payment']['change'] ?? '0') }}</span></p>
                </div>

                @if ($sub->isOpen())
                    <div class="card space-y-4" data-review-actions>
                        <h3 class="font-semibold">{{ __('Decide') }}</h3>
                        @error('action')<p class="form-error" role="alert" data-review-error>{{ $message }}</p>@enderror
                        <x-ui.field :label="__('Notes (required for approval or closing)')" for="rv-notes" error="notes">
                            <textarea id="rv-notes" wire:model="notes" rows="2" class="form-input" maxlength="1000"></textarea>
                        </x-ui.field>
                        @if ($sub->status === PosOfflineSubmission::NEEDS_REVIEW)
                            <div class="flex flex-wrap gap-2">
                                <button type="button" wire:click="retry" wire:loading.attr="disabled" class="btn btn-secondary" data-review-retry>{{ __('Check again and record') }}</button>
                                <button type="button" wire:click="postAsCharged" wire:loading.attr="disabled" class="btn btn-primary" data-review-post>{{ __('Approve and record as charged') }}</button>
                            </div>
                            <p class="text-xs text-slate-500">{{ __('Approving records the sale at the prices the customer paid. Stock is still checked: if stock is short, count or receive it first.') }}
                                @if (! $canPriceOverride && collect($sub->reasons)->whereIn('code', ['price_changed', 'tax_changed'])->isNotEmpty()) {{ __('A price difference needs a user who may manage prices.') }}@endif</p>
                        @endif
                        <div class="space-y-3 border-t border-slate-100 pt-4 dark:border-slate-700">
                            <p class="text-sm font-semibold">{{ __('Close without recording a sale') }}</p>
                            <x-ui.field :label="__('What happened to the cash?')" for="rv-outcome" error="outcome">
                                <select id="rv-outcome" wire:model="outcome" class="form-input"><option value="">{{ __('Select…') }}</option>@foreach ($outcomes as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select>
                            </x-ui.field>
                            <x-ui.field :label="__('Type the receipt total (:t) to confirm', ['t' => Decimal::format($sub->total)])" for="rv-amount" error="confirmAmount">
                                <input id="rv-amount" type="text" inputmode="decimal" wire:model="confirmAmount" class="form-input">
                            </x-ui.field>
                            <button type="button" wire:click="close" wire:loading.attr="disabled" class="btn btn-secondary text-red-700" data-review-close>{{ __('Close this offline sale') }}</button>
                        </div>
                    </div>
                @endif

                <div class="card" data-review-history>
                    <h3 class="mb-2 font-semibold">{{ __('History') }}</h3>
                    <ol class="space-y-1 text-sm">
                        @foreach ($events as $e)
                            <li><span class="text-slate-500">{{ $e->created_at->timezone($this->company()->timezone)->format('d M H:i') }}</span> · {{ __(str_replace('_', ' ', ucfirst($e->event))) }} · {{ $e->user?->name }}@if ($e->notes) · <span class="text-slate-600 dark:text-slate-300">{{ \Illuminate\Support\Str::limit($e->notes, 160) }}</span>@endif</li>
                        @endforeach
                    </ol>
                </div>
            @else
                <div class="card text-sm text-slate-500">{{ __('Select an offline sale to see its details.') }}</div>
            @endif

            <details class="card" data-review-import>
                <summary class="cursor-pointer font-semibold">{{ __('Import an exported file from a till') }}</summary>
                <p class="mt-2 text-sm text-slate-500">{{ __('Use this when a till cannot send its sales itself (for example it was set up again on another browser). Imported sales always need a decision here.') }}</p>
                <div class="mt-3 flex flex-wrap items-end gap-3">
                    <x-ui.field :label="__('File (.json)')" for="rv-import" error="importFile"><input id="rv-import" type="file" wire:model="importFile" accept=".json,application/json" class="form-input"></x-ui.field>
                    <button type="button" wire:click="import" wire:loading.attr="disabled" wire:target="import,importFile" class="btn btn-secondary" data-review-import-btn>{{ __('Import') }}</button>
                </div>
                @if ($importResults)
                    <ul class="mt-3 space-y-1 text-sm" data-import-results>@foreach ($importResults as $r)<li>{{ $r['local_ref'] ?? $r['client_uuid'] }}: {{ __(str_replace('_', ' ', ucfirst($r['status']))) }}</li>@endforeach</ul>
                @endif
            </details>
        </section>
    </div>
</div>
