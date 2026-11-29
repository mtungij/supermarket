@use('App\Support\Decimal')
<div>
    <x-ui.page-header :title="__('Stock adjustments')" :description="__(':branch · add found stock or remove damaged, expired or missing stock. Stock changes as soon as you post.', ['branch' => $branch->name])">
        <x-slot:actions>
            <a href="{{ route('inventory.movements', ['search' => 'ADJ-']) }}" class="btn btn-secondary" data-adjust-history>{{ __('View history') }}</a>
            <x-ui.pdf-button report="adjustments" :params="$pdf" />
            @if ($canAdjust)<button type="button" wire:click="create" class="btn btn-primary" data-new-adjustment><x-icon name="plus" /> {{ __('New adjustment') }}</button>@endif
        </x-slot:actions>
    </x-ui.page-header>
    @include('components.ui.flash')
    @foreach (['status', 'quantity', 'batch', 'document', 'cancellation'] as $f) @error($f) <div class="mb-4 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-800 dark:bg-red-900/30 dark:text-red-200" role="alert">{{ $message }}</div> @enderror @endforeach

    @if ($pendingOld > 0)
        <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-900/30 dark:text-amber-100" role="status" data-old-pending>
            {{ trans_choice(':count adjustment from the old approval process was never posted and did not change stock. Post it or cancel it below.|:count adjustments from the old approval process were never posted and did not change stock. Post or cancel them below.', $pendingOld) }}
            <button type="button" wire:click="$set('status', 'pending_approval')" class="ml-1 font-semibold underline">{{ __('Show them') }}</button>
        </div>
    @endif

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <h3 class="text-lg font-semibold">{{ __('History') }}</h3>
        <div class="w-full sm:w-64"><select wire:model.live="status" class="form-input" aria-label="{{ __('Status') }}"><option value="">{{ __('All adjustments') }}</option>@foreach ($statuses as $s) <option value="{{ $s->value }}">{{ __($s->label()) }}</option> @endforeach</select></div>
    </div>

    <div class="space-y-3">
        @forelse ($adjustments as $a)
            @php($poster = $a->approver ?? $a->requester)
            <div class="card" wire:key="adj-{{ $a->uuid }}" data-adjustment="{{ $a->reference }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="font-semibold">{{ $a->reference }} · {{ __($a->reason->label()) }}</p>
                        <p class="text-sm text-slate-500">
                            {{ __($a->location->name) }}
                            @if ($a->status->value === 'posted') · {{ __('Posted by :name', ['name' => $poster?->name ?? '—']) }} · {{ $a->posted_at?->setTimezone($tz)->format('d/m/Y H:i') }}
                            @else · {{ __('Created by :name', ['name' => $a->requester?->name ?? '—']) }} · {{ $a->created_at?->setTimezone($tz)->format('d/m/Y H:i') }}@endif
                        </p>
                    </div>
                    <x-ui.status :status="$a->status" />
                </div>
                <details class="mt-2 group">
                    <summary class="inline-flex min-h-11 cursor-pointer items-center text-sm font-medium text-brand-700 dark:text-brand-100">{{ __('View details') }}</summary>
                    <p class="mb-2 text-sm">{{ $a->notes }}</p>
                    @if ($a->rejection_reason)<p class="mb-2 text-sm text-red-600">{{ $a->rejection_reason }}</p>@endif
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="text-left text-xs uppercase tracking-wide text-slate-500"><tr><th class="py-1 pr-3">{{ __('Product') }}</th><th class="py-1 pr-3 text-right">{{ __('Before') }}</th><th class="py-1 pr-3 text-right">{{ __('Change') }}</th><th class="py-1 text-right">{{ __('After') }}</th></tr></thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                                @foreach ($a->lines as $l)
                                    <tr>
                                        <td class="py-2 pr-3">{{ $l->product->name }}@if ($l->batch) <span class="text-xs text-slate-500">({{ $l->batch->batch_number }})</span>@endif</td>
                                        <td class="py-2 pr-3 text-right tabular-nums">{{ $l->balance_before !== null ? Decimal::trim($l->balance_before) : '—' }}</td>
                                        <td class="py-2 pr-3 text-right tabular-nums {{ $l->direction->value === 'out' ? 'text-red-600' : 'text-brand-700' }}">{{ $l->direction->value === 'out' ? '−' : '+' }}{{ Decimal::trim($l->quantity_base) }} {{ __($l->product->baseUnit->name) }}</td>
                                        <td class="py-2 text-right tabular-nums">{{ $l->balance_after !== null ? Decimal::trim($l->balance_after) : '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
                @if ($a->status->value === 'pending_approval' && $canAdjust)
                    <div class="mt-3 flex flex-col gap-3 border-t border-slate-200 pt-3 md:flex-row md:items-end dark:border-slate-700" data-old-pending-actions>
                        <button type="button" wire:click="postPending('{{ $a->uuid }}')" wire:confirm="{{ __('Post this adjustment now? Stock changes immediately.') }}" class="btn btn-primary">{{ __('Post now') }}</button>
                        <x-ui.field class="flex-1" :label="__('Reason for cancelling')" for="cancel-{{ $a->id }}" error="cancellation"><input id="cancel-{{ $a->id }}" type="text" wire:model="cancellation" class="form-input"></x-ui.field>
                        <button type="button" wire:click="cancelPending('{{ $a->uuid }}')" class="btn btn-secondary">{{ __('Cancel adjustment') }}</button>
                    </div>
                @endif
            </div>
        @empty
            <div class="card text-center text-slate-500">{{ __('No adjustments yet.') }}</div>
        @endforelse
    </div>
    <div class="mt-4">{{ $adjustments->links() }}</div>

    <x-ui.modal wire:model="showForm" :title="__('New adjustment')" max-width="max-w-4xl">
        {{-- No <form> wrapper: the scan input below must own its Enter key. --}}
        <div class="space-y-5">
            <div class="grid gap-5 md:grid-cols-2">
                <x-ui.field :label="__('Location')" for="adj-loc" error="location"><select id="adj-loc" wire:model.live="location" class="form-input"><option value="">{{ __('Select…') }}</option>@foreach ($locations as $l) <option value="{{ $l->uuid }}">{{ __($l->name) }}</option> @endforeach</select>@error('location_id') <p class="form-error">{{ $message }}</p> @enderror</x-ui.field>
                <x-ui.field :label="__('Reason')" for="adj-reason" error="reason"><select id="adj-reason" wire:model.live="reason" class="form-input">@foreach ($reasons as $r) <option value="{{ $r->value }}">{{ __($r->label()) }}</option> @endforeach</select></x-ui.field>
                <x-ui.field class="md:col-span-2" :label="__('Explanation')" for="adj-notes" error="notes"><textarea id="adj-notes" wire:model="notes" rows="2" class="form-input" required></textarea></x-ui.field>
            </div>
            @include('livewire.partials.product-picker')
            @error('lines') <p class="form-error">{{ $message }}</p> @enderror
            <div class="space-y-3">
                @foreach ($lines as $i => $line)
                    @php($p = $products[$line['product_id']] ?? null)
                    @php($v = $preview[$i] ?? null)
                    <div wire:key="adjl-{{ $i }}" class="rounded-xl border border-slate-200 p-3 dark:border-slate-700" data-adjust-line>
                        <div class="grid gap-3 md:grid-cols-6 md:items-end">
                            <p class="font-medium md:col-span-2">{{ $p?->name }}</p>
                            <select wire:model.live="lines.{{ $i }}.product_unit_id" class="form-input" aria-label="{{ __('Unit') }}">@foreach ($this->unitsFor($line['product_id']) as $u) <option value="{{ $u->id }}">{{ __($u->unit->name) }}</option> @endforeach</select>
                            <div><input type="text" inputmode="decimal" wire:model.live.debounce.400ms="lines.{{ $i }}.quantity" class="form-input" aria-label="{{ __('Quantity') }}" placeholder="{{ __('Quantity') }}">@error("lines.$i.quantity") <p class="form-error">{{ $message }}</p> @enderror</div>
                            @if ($reason === 'count_correction')
                                <select wire:model.live="lines.{{ $i }}.direction" class="form-input" aria-label="{{ __('Direction') }}"><option value="">{{ __('Increase or decrease?') }}</option><option value="in">{{ __('Increase') }}</option><option value="out">{{ __('Decrease') }}</option></select>
                            @endif
                            @if ($p?->requiresBatch())
                                <div><select wire:model.live="lines.{{ $i }}.batch_id" class="form-input" aria-label="{{ __('Batch') }}"><option value="">{{ __('Batch…') }}</option>@foreach ($this->batchesFor($line['product_id']) as $b) <option value="{{ $b->id }}">{{ $b->batch_number }}{{ $b->expires_on ? ' · '.$b->expires_on->format('d/m/Y') : '' }}</option> @endforeach</select>@error("lines.$i.batch_id") <p class="form-error">{{ $message }}</p> @enderror</div>
                            @endif
                            <button type="button" wire:click="removeLine({{ $i }})" class="min-h-11 text-sm font-medium text-red-600 md:text-right">{{ __('Remove') }}</button>
                        </div>
                        @error("lines.$i.direction") <p class="form-error mt-2">{{ $message }}</p> @enderror
                        @if ($v && $v['before'] !== null)
                            <p @class(['mt-2 text-sm tabular-nums', 'text-red-600' => $v['short'], 'text-slate-600 dark:text-slate-300' => ! $v['short']]) data-adjust-preview>
                                {{ __('Now: :qty', ['qty' => Decimal::trim($v['before'])]) }}
                                @if ($v['change'] !== null) · {{ __('Change: :qty', ['qty' => (Decimal::isPositive($v['change']) ? '+' : '').Decimal::trim($v['change'])]) }} · <strong>{{ __('After: :qty :unit', ['qty' => Decimal::trim($v['after']), 'unit' => __($v['unit'])]) }}</strong>@endif
                                @if ($v['short']) · {{ __('Not enough stock') }}@endif
                            </p>
                        @endif
                    </div>
                @endforeach
            </div>
            <div class="flex flex-col gap-3 sm:flex-row">
                <button type="button" wire:click="post" wire:confirm="{{ __('Post this adjustment? Stock changes immediately.') }}" class="btn btn-primary" wire:loading.attr="disabled" wire:target="post" data-save-post>{{ __('Save & Post') }}</button>
                <button type="button" class="btn btn-secondary" wire:click="$set('showForm', false)">{{ __('Cancel') }}</button>
            </div>
        </div>
    </x-ui.modal>
</div>
