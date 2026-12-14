import { mergeManifest } from './manifest-merge';
import { readRoot } from './store-scope';

// IndexedDB serializes mutations across tabs. Only opaque account/scope tags,
// revision identifiers and Vault envelopes are persisted, never keys or JSON.
async function transact(key, change) {
    const db = await new Promise((resolve, reject) => {
        const req = indexedDB.open('ll-sealed-sync', 1);
        req.onupgradeneeded = () => req.result.createObjectStore('stores');
        req.onsuccess = () => resolve(req.result);
        req.onerror = req.onblocked = () => reject(new Error('Offline storage unavailable'));
    });
    try {
        return await new Promise((resolve, reject) => {
            const tx = db.transaction('stores', change ? 'readwrite' : 'readonly');
            const records = tx.objectStore('stores');
            const req = records.get(key);
            tx.onabort = () => reject(tx.error);
            tx.oncomplete = () => resolve(req.result);
            if (change) req.onsuccess = () => {
                const state = req.result ?? { pending: {} };
                change(state);
                records.put(state, key);
            };
        });
    } finally { db.close(); }
}

function namespace(scope) {
    if (!globalThis.indexedDB || !window.Vault?.unlocked?.()) return null;
    const owner = document.querySelector('meta[name="vault-user"]')?.getAttribute('content');
    return owner && 'offline/' + owner + '/' + scope;
}

// One journal slot per writer. A successful PUT acknowledges only the exact
// revisions replayed into its snapshot, never a later edit or another tab's work.
export function offlineStore(scope) {
    let key, writer, reconnect, retry, pending = {};
    const active = () => key && namespace(scope) === key;
    const offline = () => globalThis.navigator?.onLine === false;
    const seal = (kind, data) => window.Vault.sealManifest({ scope: key + '/' + kind, data });
    const open = (kind, value) => readRoot(key + '/' + kind, window.Vault.openManifest(value));

    const notify = status => window.dispatchEvent?.(new CustomEvent('ll-sync-state', { detail: { scope, status } }));

    function reset() {
        if (key) notify(null);
        clearTimeout(retry);
        if (reconnect) window.removeEventListener('online', reconnect);
        key = writer = reconnect = null;
        pending = {};
    }

    function resume(store) {
        if (reconnect) return;
        const generation = store._generation;
        let failures = 0;
        reconnect = async (event) => {
            if (event) failures = 0;
            clearTimeout(retry);
            if (generation !== store._generation || !active() || !store.loaded || store.degraded) return;
            await store._chain;
            if (generation !== store._generation || !active() || offline()) return;
            const refreshed = await store.refresh();
            if (generation !== store._generation || !active() || offline()) return;
            if (!refreshed) {
                // A network interface can be online before the server is reachable.
                if (failures < 3) retry = setTimeout(reconnect, 3000 * 2 ** failures++);
                else if (Object.keys(pending).length) notify('failed');
                return;
            }
            failures = 0;
            store.offline = false;
            if (Object.keys(pending).length) await store.flush();
            if (!Object.keys(pending).length && generation === store._generation) {
                notify(null);
                window.removeEventListener('online', reconnect);
                reconnect = null;
            }
        };
        window.addEventListener('online', reconnect);
    }

    async function commit(state, acknowledged) {
        if (!active()) return;
        const snapshot = seal('snapshot', state);
        await transact(key, (record) => {
            if ((record.version ?? -1) <= state.version) {
                record.snapshot = snapshot;
                record.version = state.version;
            }
            for (const [id, revision] of Object.entries(acknowledged)) {
                if (record.pending[id] === revision) delete record.pending[id];
            }
        });
        for (const [id, revision] of Object.entries(acknowledged)) {
            if (pending[id] === revision) delete pending[id];
        }
        if (active() && !Object.keys(pending).length) notify(null);
    }

    return {
        reset,
        async load(store, fetchServer) {
            reset();
            key = namespace(scope);
            if (!key) return fetchServer();
            const generation = store._generation;
            const cached = await transact(key).catch(() => null);
            if (!active() || generation !== store._generation) throw new Error('Store reset');
            const disconnected = offline();
            if (disconnected && !cached?.snapshot) throw new Error('No encrypted snapshot available');
            // Never substitute a cached response for an HTTP error or a failed MAC.
            const state = disconnected && cached?.snapshot ? open('snapshot', cached.snapshot) : await fetchServer();
            if (!active() || generation !== store._generation) throw new Error('Store reset');
            if (store.degraded) return state;
            store.offline = !!(disconnected && cached?.snapshot);
            if (!store.offline && cached?.version !== state.version) await commit(state, {}).catch(() => {});
            if (!active() || generation !== store._generation) throw new Error('Store reset');
            pending = cached?.pending ?? {};
            if (Object.keys(pending).length) {
                notify('pending');
                state.base = state.data;
                for (const [id, revision] of Object.entries(pending)) {
                    const edit = open('edit/' + id, revision);
                    if (edit.version > state.version) throw new Error('Offline base is newer than server');
                    state.data = mergeManifest(edit.base, edit.data, state.data);
                }
                if (!store.offline) store.touch();
            }
            if (store.offline || Object.keys(pending).length) resume(store);
            return state;
        },
        touch(store) {
            clearTimeout(store._timer);
            if (offline() && store.loaded && !store.degraded) {
                store._timer = null;
                // Seal synchronously before a lock can clear the key.
                store._chain = Promise.allSettled([store._chain, this.save(store)]).then(() => false);
            } else {
                store._timer = setTimeout(() => store.flush(), 800);
            }
        },
        async queue(store) {
            if (!active() || !store.loaded || store.degraded) return false;
            const id = writer ??= crypto.randomUUID();
            const revision = seal('edit/' + id, { version: store.version, base: store._base, data: store.data });
            pending[id] = revision;
            store.offline = true;
            resume(store);
            await transact(key, (record) => { record.pending[id] = revision; });
            if (active() && pending[id] === revision) notify('pending');
            return true;
        },
        // Explicit transactional flushes may be rolled back by their caller.
        // Only journal auto-saves scheduled by touch(), never such transactions.
        async save(store) {
            try {
                if (await this.queue(store)) {
                    // A connection can fail before the browser updates navigator.onLine.
                    if (!offline() && reconnect) {
                        clearTimeout(retry);
                        retry = setTimeout(reconnect, 3000);
                    }
                    return false;
                }
            } catch { /* surface below */ }
            notify('failed');
            store._onError?.();
            return false;
        },
        checkpoint() { return { ...pending }; },
        commit,
    };
}
