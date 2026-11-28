{{--
    Offline POS shell (cached by the service worker). STATIC: no tenant data,
    no user data, no CSRF token. Everything shown comes from IndexedDB for
    the provisioned register, and only while a cashier grant is valid.
--}}
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#059669">
    <meta name="robots" content="noindex">
    <title>ShopPilot POS · Offline</title>
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/images/pwa/icon-192.png">
    <script>try { if (localStorage.getItem('theme') === 'dark') document.documentElement.classList.add('dark'); } catch (e) {}</script>
    @fonts
    @vite(['resources/css/app.css', 'resources/js/pos/offline/shell.js'])
</head>
<body class="h-full bg-slate-50 font-sans text-slate-900 antialiased dark:bg-slate-900 dark:text-slate-100" data-offline-shell>
    <header class="sticky top-0 z-30 flex h-14 items-center gap-2 border-b border-slate-200 bg-white px-3 dark:border-slate-800 dark:bg-slate-900">
        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-600 text-white" aria-hidden="true">
            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9h18l-1.5-5h-15z"/><path d="M5 9v11h14V9"/><path d="M9 20v-6h6v6"/></svg>
        </span>
        <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-semibold" data-shell-place>ShopPilot POS</p>
            <p class="truncate text-xs text-slate-500" data-shell-cashier></p>
        </div>
        <span data-status-pill class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-full px-3 text-xs font-semibold" role="status" aria-live="polite"></span>
    </header>

    <main class="mx-auto w-full max-w-3xl space-y-4 p-3 sm:p-4" data-shell-main>
        <section class="card space-y-1" data-shell-loading><p class="text-sm text-slate-500">…</p></section>
    </main>

    <noscript><p class="p-4">JavaScript is required for the offline POS.</p></noscript>
</body>
</html>
