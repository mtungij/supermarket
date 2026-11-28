/**
 * Connectivity + sync status shared by the online POS header and the
 * offline shell: 'online' | 'offline' | 'syncing' | 'failed'.
 *
 * navigator.onLine alone lies (captive portals, dead upstream), so a
 * no-store HEAD to /up confirms reachability. Checks run on online/offline
 * events, on focus, and on a timer while the page is open: automatic sync
 * never depends only on background browser scheduling.
 */
const listeners = new Set();
let state = { connectivity: navigator.onLine ? 'online' : 'offline', sync: 'idle', error: null, lastSync: null };
let timer = null;

export const getState = () => ({ ...state, label: label() });

export function subscribe(fn) {
    listeners.add(fn);
    fn(getState());
    return () => listeners.delete(fn);
}

function set(patch) {
    state = { ...state, ...patch };
    const snapshot = getState();
    listeners.forEach((fn) => fn(snapshot));
    window.dispatchEvent(new CustomEvent('pos-offline-status', { detail: snapshot }));
}

/** The single status shown to cashiers. */
function label() {
    if (state.connectivity === 'offline') return 'offline';
    if (state.sync === 'syncing') return 'syncing';
    if (state.sync === 'failed') return 'failed';
    return 'online';
}

export async function probe() {
    if (!navigator.onLine) {
        set({ connectivity: 'offline' });
        return false;
    }
    try {
        const controller = new AbortController();
        const t = setTimeout(() => controller.abort(), 5000);
        const r = await fetch('/up', { method: 'HEAD', cache: 'no-store', credentials: 'omit', signal: controller.signal });
        clearTimeout(t);
        set({ connectivity: r.ok ? 'online' : 'offline' });
        return r.ok;
    } catch (_) {
        set({ connectivity: 'offline' });
        return false;
    }
}

export const syncing = () => set({ sync: 'syncing', error: null });
export const synced = (at) => set({ sync: 'idle', error: null, lastSync: at || new Date().toISOString() });
export const failed = (error) => set({ sync: 'failed', error: String(error?.message || error || '') });
export const setLastSync = (at) => set({ lastSync: at });

/** Start watching; onReconnect runs whenever the connection comes back. */
export function watch(onReconnect, interval = 20000) {
    if (timer) return;
    let wasOnline = state.connectivity === 'online';
    const check = async () => {
        const online = await probe();
        if (online && !wasOnline && onReconnect) onReconnect();
        wasOnline = online;
    };
    window.addEventListener('online', check);
    window.addEventListener('offline', () => { wasOnline = false; set({ connectivity: 'offline' }); });
    window.addEventListener('focus', check);
    timer = setInterval(check, interval);
    check();
}
