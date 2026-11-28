/**
 * Offline foundation on the ONLINE POS page (Alpine components; Alpine is
 * provided by Livewire). Loaded only by the POS layout.
 *
 *  - registers the service worker (scope /pos)
 *  - header status pill: Online / Offline / Syncing / Sync failed + last sync
 *  - readiness panel: provision this browser (managers), refresh the
 *    cashier's offline grant and the catalogue whenever the till is online
 *  - logout / lock: forget the local grant before the session ends
 *
 * The page passes server-trusted context (company, branch, register, user).
 * A local register is used only when it matches that context, so another
 * company's or branch's cached data is never shown or refreshed here.
 */
import * as status from './status';
import * as catalogue from './catalogue';
import * as session from './session';
import * as outbox from './outbox';
import * as sync from './sync';
import * as credentials from './credentials';
import { policy } from './pin';
import { supported, activeDevice, saveProvisioning, deviceByUuid, setLocale, markBlocked, clearBlocked, DeviceError } from './device';

const fmt = (iso, locale) => (iso ? new Date(iso).toLocaleString(locale === 'sw' ? 'sw-TZ' : 'en-GB', { dateStyle: 'medium', timeStyle: 'short' }) : '');
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

export function registerServiceWorker() {
    if (!('serviceWorker' in navigator) || !self.isSecureContext) return Promise.resolve(null);
    return navigator.serviceWorker.register('/pos-sw.js', { scope: '/pos' }).catch(() => null);
}

function posConnectivity() {
    return {
        state: status.getState(),
        init() {
            status.subscribe((s) => { this.state = s; });
        },
        get lastSyncText() {
            return fmt(this.state.lastSync, document.documentElement.lang);
        },
    };
}

function posOffline(config) {
    return {
        config,
        ready: false,           // checked local state
        supported: supported(),
        device: null,           // local register matching this page's context
        meta: null,
        session: null,
        pendingCount: 0,
        reviewCount: 0,
        syncedCount: 0,
        otherPending: 0,
        myPin: null,            // this cashier's offline PIN on this till (no secret exposed)
        pin: { open: false, password: '', secret: '', secret2: '', busy: false, error: '', done: '' },
        busy: false,
        error: '',
        errorCode: '',
        async init() {
            if (!this.supported) { this.ready = true; return; }
            registerServiceWorker();
            if (this.config.allowed === false) {
                // offline selling switched off for this company: never set up or refresh, but still hand in sales already on this till
                await this.loadLocal();
                this.ready = !!this.device;
                if (this.device) { this.device = { ...this.device, blocked: this.device.blocked || 'offline_off' }; await this.sendSales(); }
                return;
            }
            status.watch(() => this.refresh());
            await this.loadLocal();
            this.ready = true;
            if (this.device && !this.device.blocked) await this.refresh();
            if (this.device?.blocked) await this.sendSales();
            // retries without Background Sync: a timer while the POS is open
            setInterval(async () => {
                if (!this.device || this.busy || !navigator.onLine) return;
                const due = await sync.nextDue(this.device.uuid).catch(() => null);
                if (due !== null && due <= Date.now()) await this.sendSales();
            }, 20000);
        },
        async loadLocal() {
            this.device = null;
            // sales of OTHER registers on this browser are counted, never shown
            this.otherPending = (await outbox.otherDevicesWithPending(this.config.device || '').catch(() => [])).length;
            if (!this.config.device) return;
            const d = await deviceByUuid(this.config.device);
            // only the register of THIS company + branch, never another tenant's partition
            if (d && d.company.uuid === this.config.company && d.branch.uuid === this.config.branch) {
                this.device = d;
                this.meta = await catalogue.meta(d.uuid);
                this.session = await session.current(d.uuid);
                await this.loadCounts();
                await this.loadPin();
                if (this.meta) status.setLastSync(this.meta.synced_at);
                await setLocale(d.uuid, this.config.locale);
            }
        },
        get sessionIsMine() {
            return !!this.session && this.session.user_id === this.config.userId;
        },
        /** Online: make sure THIS cashier holds a fresh grant and the catalogue is current. */
        async loadCounts() {
            if (!this.device) return;
            const c = sync.counts(await outbox.list(this.device.uuid));
            [this.pendingCount, this.reviewCount, this.syncedCount] = [c.pending, c.needs_review + c.rejected, c.synced];
        },
        /** Hand in offline sales. Runs even for a register whose offline selling was turned off (its earlier sales still count). */
        async sendSales(force = false) {
            if (!this.device || !navigator.onLine) return null;
            const summary = await sync.run(this.device, { force }).catch((e) => ({ error: e?.message || 'error' }));
            await this.loadCounts();
            return summary;
        },
        async refresh() {
            if (!this.device || this.busy || !(await status.probe())) return;
            this.busy = true;
            this.error = '';
            status.syncing();
            try {
                const soon = Date.now() + 60 * 60 * 1000;
                if (!this.sessionIsMine || new Date(this.session.expires_at).getTime() < soon) {
                    this.session = await session.start(this.device, csrf());
                }
                this.meta = await catalogue.sync(this.device);
                await clearBlocked(this.device.uuid);
                await credentials.applyAccess(this.device).catch(() => {});      // drop withdrawn PINs/grants (fail closed)
                await this.loadPin();
                const summary = await this.sendSales(true);              // connection back / page load: ignore back-off, keep till order
                if (summary?.error && !summary.skipped) status.failed(new Error(summary.error)); else status.synced(new Date().toISOString());
            } catch (e) {
                this.fail(e);
            } finally {
                this.busy = false;
            }
        },
        async enable() {
            if (this.busy) return;
            this.error = '';
            // never strand unsynced sales: a browser keeps ONE register while another register's sales wait
            if (this.otherPending > 0) {
                this.error = this.config.messages?.otherPending || 'Another register on this browser still has offline sales waiting for sync.';
                return;
            }
            this.busy = true;
            try {
                navigator.storage?.persist?.().catch(() => {});
                const r = await fetch('/pos/offline/provision', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({ device: this.config.device }),
                });
                const data = await r.json().catch(() => ({}));
                if (!r.ok) throw new DeviceError(data.code || `http_${r.status}`, data.message || r.statusText, r.status);
                await saveProvisioning(data, this.config.locale);
                await this.loadLocal();
            } catch (e) {
                this.fail(e);
                this.busy = false;
                return;
            }
            this.busy = false;
            await this.refresh();
        },
        async fail(e) {
            this.error = e?.message || String(e);
            this.errorCode = e?.code || '';
            status.failed(e);
            if (e instanceof DeviceError && e.blocksDevice && this.device) {
                await markBlocked(this.device.uuid, e.code);
                this.device = await deviceByUuid(this.device.uuid);
            }
        },
        get lastSyncText() {
            return fmt(this.meta?.synced_at, this.config.locale);
        },
        async loadPin() {
            this.myPin = this.device ? await credentials.forUser(this.device.uuid, this.config.userId).catch(() => null) : null;
        },
        get pinText() {
            if (!this.myPin) return '';
            return this.myPin.disabled ? this.config.messages?.pinDisabled : this.config.messages?.pinSet;
        },
        openPin() {
            this.pin = { open: true, password: '', secret: '', secret2: '', busy: false, error: '', done: '' };
        },
        async savePin() {
            if (this.pin.busy) return;                                   // rapid clicks
            const m = this.config.messages || {};
            const rule = policy(this.pin.secret);
            if (rule) { this.pin.error = m[rule] || rule; return; }
            if (this.pin.secret !== this.pin.secret2) { this.pin.error = m.mismatch; return; }
            if (!this.pin.password) { this.pin.error = m.password; return; }
            this.pin.busy = true;
            this.pin.error = '';
            try {
                await credentials.setup(this.device, { password: this.pin.password, secret: this.pin.secret, csrf: csrf() });
                await this.loadPin();
                this.pin = { open: false, password: '', secret: '', secret2: '', busy: false, error: '', done: m.saved };
            } catch (e) {
                // the password field is cleared on every failure; the PIN never left the till
                this.pin.password = '';
                this.pin.error = e?.message || String(e);
                this.pin.busy = false;
            }
        },
        async removePin() {
            if (this.pin.busy || !this.myPin) return;
            this.pin.busy = true;
            try {
                await credentials.remove(this.device, this.config.userId, csrf());
                await this.loadPin();
                this.pin.done = this.config.messages?.removed || '';
            } catch (e) {
                this.pin.error = e?.message || String(e);
            } finally {
                this.pin.busy = false;
            }
        },
        get expiresText() {
            return fmt(this.session?.expires_at, this.config.locale);
        },
    };
}

/** Logout form: drop the local offline grant first so the next person cannot sell offline as this cashier. */
async function lockBeforeLogout(form) {
    try {
        const active = await activeDevice();
        if (active) await session.end(active, csrf(), { timeout: 1500 });
    } catch (_) { /* never block logout */ }
    form.submit();
}

// globals, like window.posScanner: usable from x-data whatever the load order
window.posConnectivity = posConnectivity;
window.posOffline = posOffline;
window.posOfflineLogout = lockBeforeLogout;
