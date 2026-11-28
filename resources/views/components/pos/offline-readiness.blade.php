{{--
    Offline readiness of THIS browser for the selected register. Context is
    server-trusted; the script only uses a local register of the same
    company + branch. wire:ignore keeps Alpine state across Livewire renders.
--}}
@props(['device', 'branch'])
@php($company = app(\App\Support\Tenancy\TenantContext::class)->company())
<div wire:ignore data-offline-panel
     x-data="posOffline(@js([
         'company' => $company->uuid, 'branch' => $branch->uuid, 'device' => $device?->uuid,
         'userId' => auth()->id(), 'locale' => app()->getLocale(),
         'allowed' => \App\Services\Pos\Offline\OfflineFeature::allowed($company),
         'messages' => [
             'otherPending' => __('This browser still holds offline sales of another register that are waiting for sync. They must be synced before this browser can be set up for a different register.'),
             'pin_short' => __('Use at least 6 digits (4-digit PINs are too easy to guess).'), 'pin_long' => __('Use at most 12 digits.'),
             'pin_simple' => __('Too simple: avoid repeated or sequential digits like 111111 or 123456.'),
             'pass_short' => __('A passphrase needs at least 8 characters.'), 'pass_long' => __('Use at most 64 characters.'),
             'mismatch' => __('The two PINs are different.'), 'password' => __('Enter your account password.'),
             'saved' => __('Offline PIN saved on this till.'), 'removed' => __('Offline PIN removed from this till.'),
             'pinSet' => __('Your offline PIN is set on this till.'), 'pinDisabled' => __('Your offline PIN was disabled after too many wrong tries.'),
         ],
     ]))"
     x-show="ready" x-cloak
     class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs dark:border-slate-700 dark:bg-slate-800/60">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <template x-if="!supported">
            <span class="text-slate-500">{{ __('This browser cannot keep selling offline. Use a current Chrome, Edge, Firefox or Safari over HTTPS.') }}</span>
        </template>

        <template x-if="supported && !device">
            <span class="flex flex-1 flex-wrap items-center gap-2" data-offline-state="not-set-up">
                <span class="text-slate-600 dark:text-slate-300">{{ __('Offline selling is not set up on this browser.') }}</span>
                @can('pos_devices.manage')
                    <button type="button" x-on:click="enable()" x-bind:disabled="busy" class="inline-flex min-h-9 items-center rounded-lg bg-brand-600 px-3 font-semibold text-white hover:bg-brand-700 disabled:opacity-60" data-enable-offline>
                        <span x-show="!busy">{{ __('Enable offline selling on this register') }}</span><span x-show="busy">{{ __('Setting up…') }}</span>
                    </button>
                @else
                    <span class="text-slate-500">{{ __('Ask a manager to enable it for this register.') }}</span>
                @endcan
            </span>
        </template>

        <template x-if="supported && device && device.blocked">
            <span class="flex flex-1 flex-wrap items-center gap-2 text-amber-800 dark:text-amber-200" data-offline-state="blocked">
                {{ __('Offline selling is turned off for this register on this browser (turned off by a manager, revoked, or set up on another browser). Sales already saved here are kept.') }}
                @can('pos_devices.manage')
                    <button type="button" x-on:click="enable()" x-bind:disabled="busy" class="inline-flex min-h-9 items-center rounded-lg border border-amber-300 px-3 font-semibold hover:bg-amber-50 dark:border-amber-700 dark:hover:bg-amber-950/40">{{ __('Set up again') }}</button>
                @endcan
            </span>
        </template>

        <template x-if="supported && device && !device.blocked">
            <span class="flex flex-1 flex-wrap items-center gap-x-3 gap-y-1" data-offline-state="ready">
                <span class="font-semibold text-brand-700 dark:text-brand-200" x-show="meta && sessionIsMine">{{ __('Ready for offline') }}</span>
                <span class="text-slate-500" x-show="meta" x-text="@js(__(':n products', ['n' => '__N__'])).replace('__N__', meta?.products ?? 0) + ' · ' + @js(__('Last sync')) + ': ' + lastSyncText" data-offline-meta></span>
                <span class="text-slate-500" x-show="sessionIsMine" x-text="@js(__('Offline access until :time', ['time' => '__T__'])).replace('__T__', expiresText)" data-offline-grant></span>
                <button type="button" x-on:click="refresh()" x-bind:disabled="busy" class="ml-auto inline-flex min-h-9 items-center rounded-lg border border-slate-300 px-3 font-semibold hover:bg-slate-100 disabled:opacity-60 dark:border-slate-600 dark:hover:bg-slate-700" data-offline-sync>
                    <span x-show="!busy">{{ __('Sync now') }}</span><span x-show="busy">{{ __('Syncing…') }}</span>
                </button>
            </span>
        </template>
    </div>
    {{-- Offline PIN for the signed-in cashier (Phase 4). The PIN is checked and kept only on this till. --}}
    <div x-show="supported && device && !device.blocked && (sessionIsMine || myPin)" class="mt-2 border-t border-slate-100 pt-2 dark:border-slate-700" data-offline-pin>
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-slate-600 dark:text-slate-300" x-show="myPin" x-text="pinText" data-pin-status></span>
            <span class="text-slate-600 dark:text-slate-300" x-show="!myPin">{{ __('Set an offline PIN to unlock this till without internet.') }}</span>
            <button type="button" x-show="!pin.open" x-on:click="openPin()" class="inline-flex min-h-9 items-center rounded-lg border border-slate-300 px-3 font-semibold hover:bg-slate-100 dark:border-slate-600 dark:hover:bg-slate-700" data-pin-open>
                <span x-text="myPin ? @js(__('Change PIN')) : @js(__('Set up offline PIN'))"></span>
            </button>
            <button type="button" x-show="myPin && !pin.open" x-on:click="removePin()" x-bind:disabled="pin.busy" class="inline-flex min-h-9 items-center rounded-lg px-3 font-semibold text-red-700 hover:bg-red-50 dark:text-red-300" data-pin-remove>{{ __('Remove PIN') }}</button>
        </div>
        <form x-show="pin.open" x-on:submit.prevent="savePin()" class="mt-2 grid gap-2 sm:grid-cols-3" data-pin-form autocomplete="off">
            <label class="text-xs text-slate-500">{{ __('Your account password') }}
                <input type="password" x-model="pin.password" autocomplete="current-password" class="form-input mt-1" data-pin-password></label>
            <label class="text-xs text-slate-500">{{ __('New offline PIN (6+ digits or a passphrase)') }}
                <input type="password" x-model="pin.secret" autocomplete="new-password" class="form-input mt-1" data-pin-secret></label>
            <label class="text-xs text-slate-500">{{ __('Repeat the PIN') }}
                <input type="password" x-model="pin.secret2" autocomplete="new-password" class="form-input mt-1" data-pin-secret2></label>
            <div class="flex flex-wrap items-center gap-2 sm:col-span-3">
                <button type="submit" x-bind:disabled="pin.busy" class="inline-flex min-h-9 items-center rounded-lg bg-brand-600 px-3 font-semibold text-white disabled:opacity-60" data-pin-save>
                    <span x-show="!pin.busy">{{ __('Save PIN') }}</span><span x-show="pin.busy">{{ __('Saving…') }}</span></button>
                <button type="button" x-on:click="pin.open = false" class="inline-flex min-h-9 items-center rounded-lg px-3 font-semibold">{{ __('Cancel') }}</button>
                <span class="text-slate-500">{{ __('Your password is checked by the server; the PIN never leaves this till. It works only on this register, for :h hours after your last online sign-in.', ['h' => config('pos.offline.grant_hours', 12)]) }}</span>
            </div>
        </form>
        <p x-show="pin.error" x-text="pin.error" class="mt-1 text-red-700 dark:text-red-300" role="alert" data-pin-error></p>
        <p x-show="pin.done && !pin.error" x-text="pin.done" class="mt-1 text-brand-700 dark:text-brand-200" data-pin-done></p>
    </div>
    <p x-show="pendingCount > 0" class="mt-1 font-semibold text-amber-800 dark:text-amber-200" data-offline-pending>
        <span x-text="@js(__(':n offline sales on this device are waiting for sync (not yet recorded on the server).', ['n' => '__N__'])).replace('__N__', pendingCount)"></span>
        <a href="/pos/offline" class="underline">{{ __('View') }}</a>
    </p>
    <p x-show="reviewCount > 0" class="mt-1 font-semibold text-red-700 dark:text-red-300" data-offline-review>
        <span x-text="@js(__(':n offline sales need a manager\'s review before they are recorded.', ['n' => '__N__'])).replace('__N__', reviewCount)"></span>
        @can('sales.void')<a href="{{ route('sales.offline-review') }}" class="underline">{{ __('Review') }}</a>@endcan
    </p>
    <p x-show="syncedCount > 0 && pendingCount === 0 && reviewCount === 0" class="mt-1 text-brand-700 dark:text-brand-200" data-offline-synced>
        <span x-text="@js(__('All :n offline sales on this device are recorded on the server.', ['n' => '__N__'])).replace('__N__', syncedCount)"></span>
    </p>
    <p x-show="otherPending > 0" class="mt-1 text-amber-800 dark:text-amber-200" data-offline-other-pending>{{ __('This browser also holds offline sales of another register waiting for sync.') }}</p>
    <p x-show="error" x-text="error" class="mt-1 text-red-700 dark:text-red-300" role="alert" data-offline-error></p>
</div>
