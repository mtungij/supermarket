{{-- Full-screen POS layout: no dashboard to navigate, no shift screen. --}}
@props(['title' => null])
<x-layouts.base :title="$title" :pwa="true" class="min-h-full">
    <header class="sticky top-0 z-30 flex h-14 items-center gap-1.5 border-b border-slate-200 bg-white px-3 sm:px-4 dark:border-slate-800 dark:bg-slate-900">
        <a href="{{ route('dashboard') }}" class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-600 text-white" aria-label="{{ __('Dashboard') }}"><x-icon name="store" /></a>
        <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-semibold">{{ app(\App\Support\Tenancy\TenantContext::class)->company()?->name }} · {{ app(\App\Support\Tenancy\TenantContext::class)->branch()?->name }}</p>
            <p class="truncate text-xs text-slate-500">{{ __('Cashier') }}: {{ auth()->user()->name }}</p>
        </div>
        {{-- Always visible (also on phones): previously the only sales link was hidden below "sm". --}}
        @if (auth()->user()->can('sales.view') || auth()->user()->can('sales.create'))
            <a href="{{ route('sales.index') }}" data-my-sales-link class="inline-flex min-h-11 min-w-11 shrink-0 items-center whitespace-nowrap justify-center gap-1.5 rounded-lg border border-slate-300 px-3 text-sm font-semibold hover:bg-slate-100 dark:border-slate-600 dark:hover:bg-slate-800"><x-icon name="receipt" class="size-4" /> <span class="max-[399px]:sr-only">{{ auth()->user()->can('sales.view') ? __('Sales') : __('My Sales') }}</span></a>
        @endif
        {{-- Connectivity / sync status (offline foundation) --}}
        <span x-data="posConnectivity()" data-connectivity :data-state="state.label" role="status" aria-live="polite"
              :title="state.lastSync ? @js(__('Last sync')) + ': ' + lastSyncText : @js(__('Never synced'))"
              :class="{
                  'bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-100': state.label === 'online',
                  'bg-slate-800 text-white dark:bg-slate-100 dark:text-slate-900': state.label === 'offline',
                  'bg-sky-50 text-sky-700 dark:bg-sky-900/40 dark:text-sky-100': state.label === 'syncing',
                  'bg-red-50 text-red-700 dark:bg-red-900/40 dark:text-red-100': state.label === 'failed',
              }"
              class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-full px-2.5 text-xs font-semibold">
            <span class="size-2 rounded-full bg-current" aria-hidden="true"></span>
            <span class="max-[479px]:sr-only" x-text="{ online: @js(__('Online')), offline: @js(__('Offline')), syncing: @js(__('Syncing')), failed: @js(__('Sync failed')) }[state.label]">{{ __('Online') }}</span>
        </span>
        <x-app.locale-switcher />
        <x-app.theme-toggle />
        <form method="POST" action="{{ route('logout') }}" class="shrink-0" x-data x-on:submit.prevent="window.posOfflineLogout ? window.posOfflineLogout($el) : $el.submit()" data-logout-form>
            @csrf
            <button type="submit" class="grid size-11 place-items-center rounded-xl text-red-600 hover:bg-red-50 dark:hover:bg-red-950/40" aria-label="{{ __('Log out') }}"><x-icon name="logout" /></button>
        </form>
    </header>
    <main class="mx-auto w-full max-w-[1600px] p-3 sm:p-4">
        {{ $slot }}
    </main>
</x-layouts.base>
