<x-layouts.company :title="__('Dashboard')">
    <x-ui.page-header :title="$company->name" :description="__('Live figures from posted sales, stock and purchases.')" />

    {{-- Company overview: compact strip --}}
    <section class="mb-5 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4" data-company-overview aria-label="{{ __('Company overview') }}">
        @foreach ([
            ['branches', __('Branches'), auth()->user()->can('viewAny', \App\Models\Branch::class) ? route('company.branches.index') : null],
            ['staff', __('Active staff'), auth()->user()->can('staff.view') ? route('company.staff.index') : null],
            ['pos_devices', __('POS devices'), auth()->user()->can('viewAny', \App\Models\PosDevice::class) ? route('company.pos-devices.index') : null],
        ] as [$key, $label, $href])
            <a @if ($href) href="{{ $href }}" @endif class="card flex items-center justify-between gap-2 px-3 py-2 hover:ring-2 hover:ring-brand-200">
                <span class="truncate text-slate-500 dark:text-slate-400">{{ $label }}</span>
                <span class="shrink-0 font-semibold tabular-nums">{{ $usage[$key]['usage'] }}<span class="font-normal text-slate-400">/{{ $usage[$key]['limit'] ?? '∞' }}</span></span>
            </a>
        @endforeach
        <a @can('subscription.view') href="{{ route('company.subscription') }}" @endcan class="card flex items-center justify-between gap-2 px-3 py-2 hover:ring-2 hover:ring-brand-200">
            <span class="truncate text-slate-500 dark:text-slate-400">{{ $subscription ? __($subscription->plan->name) : __('Subscription') }}</span>
            <span class="shrink-0 text-xs font-medium">{{ $subscription ? __(':days days left', ['days' => $subscription->daysRemaining()]) : __('None') }}</span>
        </a>
    </section>

    <livewire:company.dashboard lazy />
</x-layouts.company>
