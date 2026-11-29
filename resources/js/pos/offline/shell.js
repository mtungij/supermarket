/**
 * Offline POS shell (vanilla JS: no Livewire, no network needed).
 *
 * Phase 2: offline CASH checkout, PENDING SYNCHRONISATION. Sales are saved on
 * this device (outbox) and are not recorded on the server until the Phase 3
 * sync exists. Nothing is shown without a valid cashier grant, and only the
 * active register's partition is ever read.
 */
import * as status from './status';
import * as catalogue from './catalogue';
import * as session from './session';
import * as cartStore from './cart';
import * as outbox from './outbox';
import * as receipt from './receipt';
import * as sync from './sync';
import * as credentials from './credentials';
import * as calc from './calc';
import * as D from './decimal';
import { get } from './db';
import { activeDevice, supported, markBlocked, clearBlocked, DeviceError } from './device';
import { t, setLang, money, qty, dateTime } from './i18n';

const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const STALE_HOURS = 6;

const state = {
    device: null, meta: null, session: null, index: null,
    view: 'sell', cart: null, computed: null, records: [], pending: new Map(),
    results: [], lastRecord: null, busy: false, saveError: null, storage: null, syncing: false, syncError: null,
};

// ---- boot -------------------------------------------------------------------

async function boot() {
    if ('serviceWorker' in navigator && self.isSecureContext) navigator.serviceWorker.register('/pos-sw.js', { scope: '/pos' }).catch(() => {});
    status.subscribe(renderPill);
    if (!supported()) return render(card(t('unsupported'), t('unsupported_help')));
    try {
        state.device = await activeDevice();
    } catch (e) {
        return render(card(t('storage_unavailable'), t('storage_unavailable_help')), 'storage');
    }
    if (state.device) setLang(state.device.locale);
    renderPill(status.getState());
    status.watch(reconnected);
    checkStorage();
    await reload();
    doSync();
    // resume / retry without relying on Background Sync: a timer while the page is open
    setInterval(async () => {
        if (!state.device || !navigator.onLine || state.syncing) return;
        const due = await sync.nextDue(state.device.uuid).catch(() => null);
        if (due !== null && due <= Date.now()) doSync();
    }, 15000);
}

/** Send pending sales (and refresh manager decisions). Works even when the till is locked or blocked. */
async function doSync(force = false) {
    const d = state.device;
    if (!d || !navigator.onLine || state.syncing) return;
    state.syncing = true;
    status.syncing();
    try {
        await credentials.applyAccess(d).catch(() => {});
        const summary = await sync.run(d, { force });
        if (!summary.skipped) {
            state.records = await outbox.list(d.uuid);
            state.pending = outbox.pendingBase(state.records, state.meta?.generated_at);
            state.syncError = summary.error ? nextStep(summary.error) : null;
        }
        if (state.syncError) status.failed(new Error(state.syncError)); else status.synced(new Date().toISOString());
    } catch (e) {
        status.failed(e);
    } finally {
        state.syncing = false;
        refreshSyncViews();
    }
}

function refreshSyncViews() {
    renderMeta();
    const tab = $('[data-tab="pending"]');
    if (tab) tab.textContent = `${t('tab_pending')} (${state.records.filter((r) => r.status !== 'synced').length})`;
    if (state.view === 'pending' && $('[data-pending-list]')) renderPending();
    if (state.view === 'sync' && $('[data-sync-view]')) renderSyncView();
    const summary = $('[data-pending-summary]');
    if (summary) summary.outerHTML = pendingSummary();
}

async function checkStorage() {
    try {
        const persisted = await navigator.storage?.persisted?.();
        const granted = persisted || await navigator.storage?.persist?.();
        const est = await navigator.storage?.estimate?.();
        state.storage = { persisted: !!granted, usage: est?.usage, quota: est?.quota };
    } catch (_) {
        state.storage = { persisted: false };
    }
}

async function reload() {
    const d = state.device;
    if (!d) return render(card(t('not_set_up'), t('not_set_up_help'), onlineLink()));
    state.session = await session.current(d.uuid);
    state.meta = await catalogue.meta(d.uuid);
    if (state.meta) status.setLastSync(state.meta.synced_at);
    $('[data-shell-place]').textContent = `${d.company.name} · ${d.branch.name}`;
    $('[data-shell-cashier]').textContent = state.session ? `${t('cashier')}: ${state.session.user_name} · ${d.name}` : d.name;
    state.records = await outbox.list(d.uuid);
    state.pending = outbox.pendingBase(state.records, state.meta?.generated_at);

    // pending sales stay visible even when the till is locked or blocked
    if (d.blocked) return render(card(t('blocked'), t('blocked_help'), onlineLink()) + pendingSummary(), 'blocked');
    if (!state.session) return renderLocked();
    if (!state.meta) return render(card(t('no_catalogue'), t('no_catalogue_help'), onlineLink()), 'no-catalogue');

    state.index = await catalogue.load(d.uuid);
    state.cart = await cartStore.load(d.uuid, state.session.user_id);
    recompute();
    renderTill();
}

/** Online again: apply the server's access list first (revoked PINs/grants are dropped: fail closed). */
async function refreshAccess() {
    const d = state.device;
    if (!d || !navigator.onLine) return;
    try {
        await credentials.applyAccess(d);
        const before = state.session?.uuid;
        state.session = await session.current(d.uuid);
        if (before && !state.session) await reload();                  // this cashier's access was withdrawn
        else if (!state.session && $('[data-shell-main]')?.dataset.mode === 'locked') await renderLocked();
    } catch (_) { /* signed out or register refused: nothing to apply; selling rules are unchanged */ }
}

async function reconnected() {
    // refresh access + catalogue; a new grant needs the online POS (session + CSRF). Pending sales go with doSync().
    const d = state.device;
    await refreshAccess();
    if (!d || d.blocked || !state.session) { await doSync(); return; }
    status.syncing();
    try {
        state.meta = await catalogue.sync(d);
        await clearBlocked(d.uuid);
        status.synced(state.meta.synced_at);
        state.pending = outbox.pendingBase(state.records, state.meta.generated_at);
        if (state.meta.changed) { state.index = await catalogue.load(d.uuid); recompute(); renderTill(); }
    } catch (e) {
        status.failed(e);
        if (e instanceof DeviceError && e.blocksDevice) { await markBlocked(d.uuid, e.code); state.device = await activeDevice(); await reload(); }
    }
    renderMeta();
    await doSync(true);                                 // the connection is back: send everything now, in till order
}

// ---- shared rendering ----------------------------------------------------------

function render(html, mode = '') {
    const main = $('[data-shell-main]');
    main.dataset.mode = mode;
    main.innerHTML = html;
    $$('[data-show-pending]', main).forEach((b) => b.addEventListener('click', () => { state.view = 'pending'; renderTill(true); }));
}

function card(title, body, extra = '') {
    return `<section class="card space-y-3" data-shell-message><h1 class="text-lg font-semibold">${esc(title)}</h1><p class="text-sm text-slate-600 dark:text-slate-300">${esc(body)}</p>${extra}</section>`;
}

const onlineLink = () => `<a href="/pos" class="btn btn-primary" data-open-online>${esc(t('open_online'))}</a>`;

function pendingSummary() {
    const n = state.records.filter((r) => r.status !== 'synced').length;
    if (!n) return '<span data-pending-summary hidden></span>';
    const c = sync.counts(state.records);
    return `<section class="card mt-4 space-y-2" data-pending-summary><p class="text-sm font-semibold">${esc(t('pending_kept', { n }))}</p>
        <p class="text-xs text-slate-500">${esc([t('pending_n', { n: c.pending }), t('review_n', { n: c.needs_review }), t('synced_n', { n: c.synced })].join(' · '))}</p>
        ${state.syncError ? `<p class="text-xs text-red-700" role="alert">${esc(state.syncError)}</p>` : ''}
        <button type="button" class="btn btn-secondary" data-export-pending>${esc(t('export'))}</button></section>`;
}

const PILL = {
    online: 'bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-100',
    offline: 'bg-slate-800 text-white dark:bg-slate-100 dark:text-slate-900',
    syncing: 'bg-sky-50 text-sky-700 dark:bg-sky-900/40 dark:text-sky-100',
    failed: 'bg-red-50 text-red-700 dark:bg-red-900/40 dark:text-red-100',
};

function renderPill(s) {
    const pill = $('[data-status-pill]');
    if (!pill) return;
    pill.className = `inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-full px-3 text-xs font-semibold ${PILL[s.label]}`;
    pill.dataset.state = s.label;
    pill.innerHTML = `<span class="size-2 rounded-full bg-current" aria-hidden="true"></span>${esc(t(`status_${s.label}`))}`;
    pill.title = s.lastSync ? `${t('last_sync')}: ${dateTime(s.lastSync)}` : t('never_synced');
    renderMeta();
    const back = $('[data-back-online]');
    if (back) back.classList.toggle('hidden', s.connectivity !== 'online');
}

function stockStale() {
    if (!state.meta) return false;
    const old = Date.now() - new Date(state.meta.generated_at).getTime() > STALE_HOURS * 3600 * 1000;
    const priced = state.meta.valid_until && new Date(state.meta.valid_until) <= new Date();
    return { old, priced, any: old || priced };
}

function renderMeta() {
    const box = $('[data-shell-meta]');
    if (!box || !state.meta || !state.session) return;
    const s = status.getState();
    const stale = stockStale();
    const c = sync.counts(state.records);
    box.innerHTML = `
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <p><span class="text-slate-500">${esc(t('last_sync'))}:</span> <span class="font-medium" data-last-sync>${esc(dateTime(state.meta.synced_at))}</span>
               · <span data-product-count>${esc(t('products_n', { n: state.meta.products }))}</span></p>
            <button type="button" class="btn btn-secondary" data-retry-sync ${s.connectivity === 'offline' || s.sync === 'syncing' ? 'disabled' : ''}>${esc(t('retry_sync'))}</button>
        </div>
        ${s.sync === 'failed' && s.error ? `<p class="text-xs text-red-700 dark:text-red-300" role="alert" data-sync-error>${esc(t('sync_failed'))}: ${esc(s.error)}</p>` : ''}
        ${stale.old ? `<p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:bg-amber-900/30 dark:text-amber-100" data-stock-stale>${esc(t('stock_stale', { time: dateTime(state.meta.generated_at) }))}</p>` : ''}
        ${stale.priced ? `<p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:bg-amber-900/30 dark:text-amber-100" data-stale>${esc(t('prices_stale'))}</p>` : ''}
        ${state.storage && !state.storage.persisted ? `<p class="text-xs text-slate-500" data-storage-note>${esc(t('storage_not_persistent'))}</p>` : ''}
        <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
            <span>${esc(t('session_until', { time: dateTime(state.session.expires_at) }))}</span>
            <span data-pending-count>${esc(t('pending_n', { n: c.pending }))}${c.needs_review ? ` · ${esc(t('review_n', { n: c.needs_review }))}` : ''}${c.synced ? ` · ${esc(t('synced_n', { n: c.synced }))}` : ''}</span>
        </div>`;
    $('[data-retry-sync]', box)?.addEventListener('click', async () => { if (await status.probe()) { await reconnected(); await doSync(true); } });
}

// ---- till -----------------------------------------------------------------

function recompute() {
    state.computed = cartStore.compute(state.cart, state.index, state.meta.settings, state.session, state.pending);
}

function renderTill(keepView = false) {
    if (!keepView && state.view === 'pending' && !state.session) state.view = 'sell';
    const n = state.records.filter((r) => r.status !== 'synced').length;
    const tab = (id, label) => `<button type="button" role="tab" data-tab="${id}" aria-selected="${state.view === id}" class="min-h-10 rounded-lg px-4 text-sm font-semibold ${state.view === id ? 'bg-white shadow-sm dark:bg-slate-700' : 'text-slate-600 dark:text-slate-300'}">${esc(label)}</button>`;
    render(`
        <div class="rounded-xl border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-900/30 dark:text-amber-100" data-offline-mode-banner>
            <span class="font-semibold">${esc(t('offline_mode'))}</span> ${esc(t('offline_mode_help'))}</div>
        <div class="hidden rounded-xl border border-brand-200 bg-brand-50 px-3 py-2 text-sm text-brand-800 dark:border-brand-800 dark:bg-brand-900/30 dark:text-brand-100" data-back-online>
            ${esc(t('back_online'))} <a href="/pos" class="font-semibold underline">${esc(t('open_online'))}</a></div>
        <section class="card space-y-3" data-shell-meta></section>
        <div class="flex gap-1 rounded-xl bg-slate-100 p-1 dark:bg-slate-800" role="tablist">${tab('sell', t('tab_sell'))}${tab('pending', `${t('tab_pending')} (${n})`)}${tab('sync', t('tab_sync'))}</div>
        <div data-view></div>
        ${state.session ? `<div class="flex justify-end"><button type="button" class="btn btn-secondary" data-lock>${esc(t('lock'))}</button></div>` : ''}`, 'till');
    renderMeta();
    renderPill(status.getState());
    $$('[data-tab]').forEach((b) => b.addEventListener('click', () => { state.view = b.dataset.tab; state.lastRecord = null; renderTill(true); }));
    $('[data-lock]')?.addEventListener('click', lockTill);
    if (state.view === 'pending') renderPending();
    else if (state.view === 'sync') renderSyncView();
    else if (state.lastRecord) renderDone();
    else renderSell();
}

async function lockTill() {
    // the cart stays saved for this cashier; completed sales are never touched
    await session.end(state.device, null);
    state.view = 'sell';
    state.lastRecord = null;
    await reload();
}

function renderSell() {
    const view = $('[data-view]');
    view.innerHTML = `
        <section class="card space-y-3" data-shell-lookup>
            <label for="offline-scan" class="text-sm font-semibold">${esc(t('scan_label'))}</label>
            <input id="offline-scan" data-barcode-scan type="search" inputmode="search" autocomplete="off" autocapitalize="off" spellcheck="false"
                   class="form-input text-lg" placeholder="${esc(t('scan_placeholder'))}" autofocus>
            <div data-shell-message-line aria-live="polite"></div>
            <ul class="divide-y divide-slate-100 dark:divide-slate-700" data-shell-results></ul>
        </section>
        <section class="card space-y-3" data-cart></section>
        <section class="card space-y-3" data-checkout></section>`;
    const input = $('#offline-scan');
    input.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        const code = input.value;
        const hit = state.index.lookup(code);
        if (hit) { addToCart(hit.product, hit.unit, hit.barcode); input.value = ''; showResults([]); message(''); return; }
        const list = state.index.search(code);
        showResults(list);
        message(list.length ? '' : t('not_found', { code: code.trim() }), !list.length);
    });
    input.addEventListener('input', () => showResults(input.value.trim().length >= 2 ? state.index.search(input.value) : []));
    renderCart();
}

function focusScan() {
    requestAnimationFrame(() => $('#offline-scan')?.focus({ preventScroll: true }));
}

function message(text, error = false) {
    const el = $('[data-shell-message-line]');
    if (el) el.innerHTML = text ? `<p class="text-sm ${error ? 'text-red-700 dark:text-red-300' : 'text-slate-600'}" ${error ? 'role="alert"' : ''}>${esc(text)}</p>` : '';
}

const estimate = (p) => D.sub(p.available || '0', state.pending.get(p.id) || '0', D.QTY);

function showResults(list) {
    state.results = list;
    const ul = $('[data-shell-results]');
    if (!ul) return;
    ul.innerHTML = list.map((p, i) => {
        const unit = p.units.find((u) => u.id === p.base_product_unit_id) || p.units[0];
        const est = estimate(p);
        return `<li><button type="button" data-result="${i}" class="flex w-full items-center justify-between gap-3 py-3 text-left hover:bg-slate-50 dark:hover:bg-slate-800">
            <span class="min-w-0"><span class="block truncate font-medium">${esc(p.name)}</span><span class="block text-xs ${D.isPositive(est) ? 'text-slate-500' : 'text-amber-700 dark:text-amber-300'}">${esc(p.sku)} · ${esc(t('est_stock'))}: ${esc(qty(est))} ${esc(p.base_unit || '')}</span></span>
            <span class="shrink-0 font-semibold tabular-nums">${esc(money(unit?.price, state.meta.settings.currency))}</span></button></li>`;
    }).join('');
    $$('[data-result]', ul).forEach((b) => b.addEventListener('click', () => {
        const p = state.results[Number(b.dataset.result)];
        addToCart(p, p.units.find((u) => u.id === p.base_product_unit_id) || p.units[0], null);
        $('#offline-scan').value = '';
        showResults([]);
    }));
}

async function persistCart() {
    try {
        await cartStore.save(state.cart);
        state.saveError = null;
    } catch (e) {
        state.saveError = e;   // the cart still works in memory; completed sales use their own transaction
    }
}

async function addToCart(product, unit, barcode) {
    if (!(Number(unit.price) > 0)) { message(t('no_price', { product: product.name }), true); return; }
    cartStore.addItem(state.cart, product, unit, barcode);
    recompute();
    renderCart();
    await persistCart();
    focusScan();
}

function errorText(err) {
    return err ? t(`e_${err.key}`, err.params || {}) : '';
}

function renderCart() {
    const box = $('[data-cart]');
    if (!box) return;
    const c = state.computed;
    const cur = state.meta.settings.currency;
    if (!c.lines.length) {
        box.innerHTML = `<p class="py-6 text-center text-sm text-slate-500" data-cart-empty>${esc(t('cart_empty'))}</p>`;
    } else {
        box.innerHTML = `<ul class="divide-y divide-slate-100 dark:divide-slate-700" data-cart-lines>${c.lines.map((l, i) => `
            <li class="space-y-2 py-3" data-cart-line="${i}" data-product="${esc(l.product?.sku || '')}">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0"><p class="font-medium">${esc(l.product?.name || '?')}</p>
                        ${l.unit ? `<p class="text-xs text-slate-500">${esc(money(l.unit.price, cur))} / ${esc(l.unit.name)}${l.product ? ` · ${esc(t('tax'))} ${esc(qty(l.product.tax_rate))}%` : ''}</p>` : ''}</div>
                    <p class="shrink-0 font-semibold tabular-nums" data-line-total>${l.money ? esc(D.format(l.money.total)) : '—'}</p>
                </div>
                <div class="flex flex-wrap items-end gap-2">
                    <label class="text-xs text-slate-500">${esc(t('qty'))}
                        <input type="text" inputmode="decimal" value="${esc(l.quantity)}" data-qty="${i}" class="form-input mt-1 w-24 tabular-nums"></label>
                    ${l.product && l.product.units.length > 1 ? `<label class="text-xs text-slate-500">${esc(t('unit'))}
                        <select data-unit="${i}" class="form-input mt-1 w-auto">${l.product.units.map((u) => `<option value="${u.id}" ${u.id === l.product_unit_id ? 'selected' : ''}>${esc(u.name)}${u.is_base ? '' : ` (${esc(qty(u.factor))})`}</option>`).join('')}</select></label>` : ''}
                    ${c.canDiscount ? `<label class="text-xs text-slate-500">${esc(t('discount'))}
                        <input type="text" inputmode="decimal" value="${esc(l.discount === '0' ? '' : l.discount)}" placeholder="0" data-discount="${i}" class="form-input mt-1 w-28 tabular-nums"></label>` : ''}
                    <button type="button" data-remove="${i}" class="ml-auto inline-flex min-h-10 items-center rounded-lg px-3 text-sm font-medium text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40">${esc(t('remove'))}</button>
                </div>
                ${l.error ? `<p class="text-sm text-red-700 dark:text-red-300" role="alert" data-line-error>${esc(errorText(l.error))}</p>` : ''}
                ${l.stock_warning ? `<p class="text-xs text-amber-700 dark:text-amber-300" data-stock-warning>${esc(t('stock_warning', { left: qty(D.add(l.stock_left, l.quantity_base, D.QTY)), unit: l.product.base_unit || '' }))}</p>` : ''}
            </li>`).join('')}</ul>`;
    }
    $$('[data-qty]', box).forEach((el) => el.addEventListener('change', () => updateLine(Number(el.dataset.qty), { quantity: el.value })));
    $$('[data-unit]', box).forEach((el) => el.addEventListener('change', () => updateLine(Number(el.dataset.unit), { product_unit_id: Number(el.value) })));
    $$('[data-discount]', box).forEach((el) => el.addEventListener('change', () => updateLine(Number(el.dataset.discount), { discount: el.value || '0' })));
    $$('[data-remove]', box).forEach((el) => el.addEventListener('click', () => { state.cart.lines.splice(Number(el.dataset.remove), 1); recompute(); renderCart(); persistCart(); }));
    renderCheckout();
}

function updateLine(i, patch) {
    Object.assign(state.cart.lines[i], patch);
    recompute();
    renderCart();
    persistCart();
}

function renderCheckout() {
    const box = $('[data-checkout]');
    if (!box) return;
    const c = state.computed;
    const cur = state.meta.settings.currency;
    const T = c.totals;
    const noCash = !state.meta.payment_methods?.length;
    box.innerHTML = `
        <dl class="space-y-1 text-sm" data-totals>
            <div class="flex justify-between"><dt class="text-slate-500">${esc(t('r_subtotal'))}</dt><dd class="tabular-nums">${esc(D.format(T.subtotal))}</dd></div>
            <div class="flex justify-between"><dt class="text-slate-500">${esc(t('r_discount'))}</dt><dd class="tabular-nums">−${esc(D.format(T.discount))}</dd></div>
            <div class="flex justify-between" ${D.isPositive(T.tax) ? '' : 'hidden'}><dt class="text-slate-500">${esc(state.meta.settings.prices_include_tax ? t('r_vat_incl') : t('r_vat'))}</dt><dd class="tabular-nums" data-total-tax>${esc(D.format(T.tax))}</dd></div>
            <div class="flex items-baseline justify-between border-t border-slate-100 pt-2 dark:border-slate-700"><dt class="font-semibold">${esc(t('r_total'))}</dt><dd class="text-2xl font-bold tabular-nums" data-total>${esc(cur)} ${esc(D.format(T.total))}</dd></div>
        </dl>
        ${noCash ? `<p class="text-sm text-red-700" role="alert">${esc(t('no_cash_method'))}</p>` : ''}
        <label for="offline-cash" class="block text-sm font-semibold">${esc(t('cash_received'))}</label>
        <input id="offline-cash" type="text" inputmode="decimal" autocomplete="off" class="form-input text-xl tabular-nums" data-cash ${c.valid ? '' : 'disabled'}>
        <p class="text-lg font-semibold" data-change aria-live="polite"></p>
        <p class="text-xs text-slate-500">${esc(t('cash_only'))}</p>
        ${state.saveError ? `<p class="text-sm text-amber-700" data-cart-save-warning>${esc(t('cart_not_saved'))}</p>` : ''}
        <div data-save-error></div>
        <div class="grid gap-2 sm:grid-cols-2">
            <button type="button" class="btn btn-secondary" data-clear ${c.lines.length ? '' : 'disabled'}>${esc(t('clear_cart'))}</button>
            <button type="button" class="btn btn-primary" data-complete disabled>${esc(t('complete'))}</button>
        </div>`;
    const cash = $('[data-cash]', box);
    const btn = $('[data-complete]', box);
    const update = () => {
        const out = $('[data-change]', box);
        btn.disabled = true;
        if (!c.valid || noCash || !cash.value.trim()) { out.textContent = ''; return; }
        try {
            const p = calc.cash(cash.value, T.total);
            out.textContent = `${t('r_change')}: ${cur} ${D.format(p.change)}`;
            out.className = 'text-lg font-semibold';
            btn.disabled = state.busy;
        } catch (e) {
            out.textContent = t(`e_${e.key}`, e.params || {});
            out.className = 'text-sm text-red-700 dark:text-red-300';
        }
    };
    cash.addEventListener('input', update);
    cash.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !btn.disabled) { e.preventDefault(); completeSale(cash.value); } });
    btn.addEventListener('click', () => completeSale(cash.value));
    $('[data-clear]', box).addEventListener('click', async () => {
        state.cart = cartStore.fresh(state.device.uuid, state.session.user_id);
        recompute();
        renderCart();
        await persistCart();
        focusScan();
    });
}

async function completeSale(tenderedInput) {
    if (state.busy) return;                           // duplicate submission (double click / Enter + click)
    state.busy = true;
    $$('[data-complete], [data-clear], [data-cash]').forEach((el) => { el.disabled = true; });
    const errorBox = $('[data-save-error]');
    try {
        // the grant must still be valid at the moment of sale
        state.session = await session.current(state.device.uuid);
        if (!state.session) { await reload(); return; }
        recompute();
        const payment = calc.cash(tenderedInput, state.computed.totals.total);
        const clock = (await get('registry', 'clock').catch(() => null))?.offset || 0;
        const { record } = await outbox.complete({ device: state.device, session: state.session, cart: state.cart, computed: state.computed, meta: state.meta, payment, clockOffset: clock });
        state.lastRecord = record;
        state.records = await outbox.list(state.device.uuid);
        state.pending = outbox.pendingBase(state.records, state.meta?.generated_at);
        state.cart = cartStore.fresh(state.device.uuid, state.session.user_id);
        await persistCart();
        recompute();
        renderTill(true);
        if (navigator.onLine) doSync();                   // send it right away when there is a connection
    } catch (e) {
        const code = e instanceof calc.CalcError ? `e_${e.key}` : (e.code ? `save_${e.code}` : 'save_storage_failed');
        if (errorBox) {
            errorBox.innerHTML = `<div class="rounded-xl border-2 border-red-500 bg-red-50 p-3 text-sm text-red-900 dark:bg-red-950/40 dark:text-red-100" role="alert" data-sale-not-saved>
                <p class="font-bold">${esc(t('not_saved_title'))}</p><p>${esc(t(code, e.params || {}))}</p><p class="mt-1 text-xs">${esc(e.message || '')}</p></div>`;
        }
        $$('[data-clear], [data-cash]').forEach((el) => { el.disabled = false; });
        if (e?.code === 'session_expired') await reload();
    } finally {
        state.busy = false;
    }
}

function renderDone() {
    const r = state.lastRecord;
    const s = r.sale;
    $('[data-view]').innerHTML = `
        <section class="card space-y-4 text-center" role="status" data-sale-saved="${esc(s.local_ref)}">
            <p class="mx-auto inline-flex rounded-full bg-amber-100 px-3 py-1 text-xs font-bold uppercase tracking-wide text-amber-900 dark:bg-amber-900/40 dark:text-amber-100">${esc(t('r_pending'))}</p>
            <h1 class="text-xl font-semibold">${esc(t('saved_title', { ref: s.local_ref }))}</h1>
            <p class="text-sm text-slate-600 dark:text-slate-300">${esc(t('saved_help'))}</p>
            <p class="text-3xl font-bold tabular-nums">${esc(s.currency)} ${esc(D.format(s.totals.total))}</p>
            ${D.isPositive(s.payment.change) ? `<p class="rounded-xl bg-amber-50 px-4 py-3 text-xl font-semibold text-amber-900 dark:bg-amber-900/30 dark:text-amber-100" data-change-due>${esc(t('r_change'))}: ${esc(D.format(s.payment.change))}</p>` : ''}
            <div class="grid gap-3 sm:grid-cols-2">
                <button type="button" class="btn btn-secondary" data-print>${esc(t('print_receipt'))}</button>
                <button type="button" class="btn btn-primary" data-new-sale>${esc(t('new_sale'))}</button>
            </div>
        </section>`;
    $('[data-print]').addEventListener('click', () => receipt.print(r, state.meta.settings, state.device.receipt_paper_width));
    $('[data-new-sale]').addEventListener('click', () => { state.lastRecord = null; renderTill(true); focusScan(); });
    $('[data-new-sale]').focus();
}

async function renderPending() {
    const records = state.records;
    const checks = await Promise.all(records.map((r) => outbox.verify(r)));
    const tone = { pending: 'bg-amber-50 text-amber-800 dark:bg-amber-900/30 dark:text-amber-100', synced: 'bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-100',
        needs_review: 'bg-red-50 text-red-700 dark:bg-red-900/30 dark:text-red-200', rejected: 'bg-red-50 text-red-700 dark:bg-red-900/30 dark:text-red-200' };
    const statusBadge = (r) => {
        const st = r.sync?.resolution && r.status === 'rejected' ? 'closed' : r.status;
        return `<span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ${tone[r.status] || tone.pending}" data-sync-status="${esc(r.status)}">${esc(t(`st_${st}`))}</span>`;
    };
    const detail = (r) => {
        if (r.status === 'synced' && r.sync.server) {
            return `<p class="text-xs text-brand-700 dark:text-brand-200" data-server-ref>${esc(t('server_ref'))}: <span class="font-semibold">${esc(r.sync.server.sale_number)}</span>
                ${navigator.onLine ? ` · <a href="${esc(r.sync.server.receipt_url)}" target="_blank" rel="noopener" class="underline" data-official-receipt>${esc(t('official_receipt'))}</a>` : ''}</p>`;
        }
        if ((r.status === 'needs_review' || r.status === 'rejected') && r.sync.reasons?.length) {
            return `<p class="text-xs text-red-700 dark:text-red-300" data-sync-reason>${esc(t('sync_reason'))}: ${esc(r.sync.reasons.map((x) => x.message).join(' '))}</p>
                <p class="text-xs text-slate-500">${esc(t('reconcile_note'))}</p>`;
        }
        if (r.status === 'pending' && r.sync.last_error) {
            return `<p class="text-xs text-slate-500" data-next-try>${esc(r.sync.next_attempt_at ? t('next_try', { time: dateTime(r.sync.next_attempt_at) }) : '')}</p>`;
        }
        return '';
    };
    $('[data-view]').innerHTML = `
        <section class="card space-y-3" data-pending-list>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-semibold">${esc(t('pending_title'))}</h2>
                ${records.length ? `<button type="button" class="btn btn-secondary" data-export-pending>${esc(t('export'))}</button>` : ''}
            </div>
            <p class="text-xs text-slate-500">${esc(t('pending_help'))}</p>
            ${records.length ? `<ul class="divide-y divide-slate-100 dark:divide-slate-700">${records.map((r, i) => `
                <li class="flex flex-wrap items-center justify-between gap-3 py-3" data-pending-row="${esc(r.sale.local_ref)}">
                    <div class="min-w-0">
                        <p class="font-medium">${esc(r.sale.local_ref)}</p>
                        <p class="text-xs text-slate-500">${esc(dateTime(r.sale.created_at, state.meta?.settings?.timezone))} · ${esc(r.sale.cashier_name)} · ${esc(t('items_n', { n: r.sale.lines.length }))}</p>
                        ${checks[i] ? '' : `<p class="text-xs font-semibold text-red-700" role="alert" data-integrity-failed>${esc(t('integrity_failed'))}</p>`}
                        ${detail(r)}
                    </div>
                    <div class="flex items-center gap-3">
                        <span class="font-semibold tabular-nums">${esc(r.sale.currency)} ${esc(D.format(r.sale.totals.total))}</span>
                        ${statusBadge(r)}
                        <button type="button" class="inline-flex min-h-10 items-center rounded-lg px-3 text-sm font-medium text-brand-700 hover:bg-brand-50 dark:text-brand-100" data-reprint="${i}">${esc(t('receipt'))}</button>
                    </div>
                </li>`).join('')}</ul>` : `<p class="py-6 text-center text-sm text-slate-500" data-pending-empty>${esc(t('pending_empty'))}</p>`}
        </section>`;
    $$('[data-reprint]').forEach((b) => b.addEventListener('click', () => receipt.print(records[Number(b.dataset.reprint)], state.meta.settings, state.device.receipt_paper_width)));
    $('[data-export-pending]')?.addEventListener('click', () => outbox.exportFile(state.device, records));
}

document.addEventListener('click', (e) => {
    if (e.target.closest('[data-export-pending]') && !e.target.closest('[data-pending-list]') && state.device) outbox.exportFile(state.device, state.records);
});

// ---- locked till: offline PIN unlock ---------------------------------------------------

async function renderLocked(selected = null, error = '') {
    const d = state.device;
    let people = [];
    try { people = await credentials.unlockable(d); } catch (_) { /* storage trouble: no unlock offered */ }
    const row = (p) => {
        const note = { grant_expired: t('u_grant_expired'), disabled: t('u_disabled'), locked: t('u_locked_until', { time: dateTime(p.locked_until) }) }[p.state];
        return `<li class="flex flex-wrap items-center justify-between gap-2 py-2" data-unlock-row="${p.user_id}">
            <span class="font-medium">${esc(p.user_name)}${p.state === 'ready' ? `<span class="block text-xs font-normal text-slate-500">${esc(t('u_until', { time: dateTime(p.expires_at) }))}</span>` : ''}</span>
            ${p.state === 'ready' || p.state === 'locked'
                ? `<button type="button" class="btn btn-primary" data-unlock-as="${p.user_id}">${esc(t('u_unlock_as', { name: p.user_name }))}</button>`
                : `<span class="text-xs text-amber-800 dark:text-amber-200" data-unlock-state="${p.state}">${esc(note)}</span>`}
        </li>`;
    };
    const chosen = people.find((p) => p.user_id === selected);
    render(card(t('locked'), people.length ? t('u_help') : t('locked_help'), onlineLink())
        + (people.length ? `<section class="card mt-4 space-y-3" data-unlock>
            <h2 class="font-semibold">${esc(t('u_title'))}</h2>
            <ul class="divide-y divide-slate-100 dark:divide-slate-700">${people.map(row).join('')}</ul>
            ${chosen ? `<form class="space-y-2" data-unlock-form>
                <label for="offline-pin" class="text-sm font-semibold">${esc(t('u_enter', { name: chosen.user_name }))}</label>
                <input id="offline-pin" type="password" autocomplete="off" autocapitalize="off" spellcheck="false" class="form-input text-lg tracking-widest" maxlength="64" required>
                <button type="submit" class="btn btn-primary w-full" data-unlock-submit>${esc(t('u_unlock'))}</button>
            </form>` : ''}
            ${error ? `<p class="text-sm text-red-700 dark:text-red-300" role="alert" data-unlock-error>${esc(error)}</p>` : ''}
            <p class="text-xs text-slate-500" data-unlock-note>${esc(t('u_revocation_note'))}</p>
        </section>` : '')
        + pendingSummary(), 'locked');
    $$('[data-unlock-as]').forEach((b) => b.addEventListener('click', () => renderLocked(Number(b.dataset.unlockAs))));
    const form = $('[data-unlock-form]');
    if (form) {
        $('#offline-pin').focus();
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = $('[data-unlock-submit]');
            if (btn.disabled) return;                                   // rapid clicks / Enter repeats
            btn.disabled = true;
            btn.textContent = t('u_checking');
            try {
                await credentials.unlock(d, chosen.user_id, $('#offline-pin').value);
                state.view = 'sell';
                await reload();
            } catch (err) {
                const msg = err instanceof credentials.UnlockError ? t(`u_e_${err.code}`, { time: dateTime(err.params?.until), left: err.params?.left ?? 0 }) : (err?.message || String(err));
                await renderLocked(chosen.user_id, msg);
            }
        });
    }
}

// ---- sync management -------------------------------------------------------------------

/** A sync problem code -> what the cashier should do (translated). */
function nextStep(code) {
    const NEXT = { signed_out: 'n_signed_out', session_expired: 'n_signed_out', forbidden: 'n_forbidden', network: 'n_network', timeout: 'n_network', server_busy: 'n_network', no_result: 'n_network',
        device_revoked: 'n_device', signature_invalid: 'n_device', device_unknown: 'n_device', branch_mismatch: 'n_branch' };
    return t(NEXT[code] || 'n_other', { error: code });
}

async function renderSyncView() {
    const view = $('[data-view]');
    if (!view) return;
    const recs = state.records;
    const c = sync.counts(recs);
    const pendingValue = recs.filter((r) => r.status === 'pending').reduce((sum, r) => D.add(sum, r.sale.totals.total, D.MONEY), '0.00');
    const lastOk = await get('registry', `last-ok-sync:${state.device.uuid}`).catch(() => null);
    const lastTry = await get('registry', `last-sync:${state.device.uuid}`).catch(() => null);
    const s = status.getState();
    const cur = state.meta?.settings?.currency || '';
    const steps = [];
    if (s.connectivity === 'offline') steps.push(t('n_offline'));
    // every distinct problem, from the last attempt and from each waiting sale, each with its next step
    const retrying = recs.filter((r) => r.status === 'pending' && r.sync.last_error);
    const codes = new Set([lastTry?.summary?.error, ...retrying.map((r) => r.sync.last_error)].filter(Boolean));
    if (s.connectivity !== 'offline') for (const msg of new Set([...codes].map(nextStep))) steps.push(msg);
    if (retrying.length) steps.push(t('n_retrying', { n: retrying.length }));
    if (c.needs_review) steps.push(t('n_review', { n: c.needs_review }));
    if (c.rejected) steps.push(t('n_rejected', { n: c.rejected }));
    const tile = (key, label, value, extra = '') => `<div class="rounded-xl bg-slate-50 p-3 dark:bg-slate-800/60" data-sync-tile="${key}"><p class="text-xs text-slate-500">${esc(label)}</p><p class="text-xl font-semibold tabular-nums">${esc(value)}</p>${extra}</div>`;
    view.innerHTML = `
        <section class="card space-y-4" data-sync-view>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-semibold">${esc(t('sync_title'))}</h2>
                <span class="text-sm font-semibold" data-sync-state="${esc(s.label)}">${esc(t(`status_${s.label}`))}</span>
            </div>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                ${tile('pending', t('st_pending'), String(c.pending), `<p class="text-xs text-slate-500 tabular-nums" data-pending-value>${esc(cur)} ${esc(D.format(pendingValue))}</p>`)}
                ${tile('synced', t('st_synced'), String(c.synced))}
                ${tile('review', t('st_needs_review'), String(c.needs_review))}
                ${tile('rejected', t('st_rejected'), String(c.rejected))}
            </div>
            <dl class="grid gap-1 text-sm sm:grid-cols-2">
                <div><dt class="text-xs text-slate-500">${esc(t('last_ok_sync'))}</dt><dd data-last-ok-sync>${esc(lastOk?.at ? dateTime(lastOk.at) : t('never_synced'))}</dd></div>
                <div><dt class="text-xs text-slate-500">${esc(t('last_attempt'))}</dt><dd>${esc(lastTry?.at ? dateTime(lastTry.at) : '—')}</dd></div>
            </dl>
            <button type="button" class="btn btn-primary w-full sm:w-auto" data-sync-retry ${s.connectivity === 'offline' || state.syncing ? 'disabled' : ''}>${esc(state.syncing ? t('status_syncing') : t('sync_now'))}</button>
            <div data-sync-steps>${steps.length ? `<h3 class="text-sm font-semibold">${esc(t('next_steps'))}</h3><ul class="mt-1 list-disc space-y-1 pl-5 text-sm">${steps.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>` : `<p class="text-sm text-brand-700 dark:text-brand-200" data-sync-all-good>${esc(t('n_all_good'))}</p>`}</div>
            <p class="text-xs text-slate-500">${esc(t('sync_never_delete'))}</p>
        </section>`;
    $('[data-sync-retry]')?.addEventListener('click', async (e) => {
        if (e.currentTarget.disabled) return;
        e.currentTarget.disabled = true;                              // rapid clicks; other tabs are held off by the sync lock
        if (await status.probe()) await doSync(true);
        renderSyncView();
    });
}

boot().catch((e) => render(card(t('error'), e?.message || String(e))));
