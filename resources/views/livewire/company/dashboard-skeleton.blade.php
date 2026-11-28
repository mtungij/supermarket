<div class="space-y-5" data-dashboard-skeleton aria-busy="true" aria-label="{{ __('Loading dashboard…') }}">
    <div class="h-11 w-full max-w-xl animate-pulse rounded-xl bg-slate-200 dark:bg-slate-700"></div>
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        @for ($i = 0; $i < 8; $i++)
            <div class="card space-y-3 p-4"><div class="h-3 w-24 animate-pulse rounded bg-slate-200 dark:bg-slate-700"></div><div class="h-6 w-32 animate-pulse rounded bg-slate-200 dark:bg-slate-700"></div></div>
        @endfor
    </div>
    <div class="grid gap-4 lg:grid-cols-3">
        <div class="card h-64 animate-pulse lg:col-span-2"></div>
        <div class="card h-64 animate-pulse"></div>
    </div>
</div>
