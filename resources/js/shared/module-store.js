import { offlineStore } from './offline-store.js';
import { readRoot } from './store-scope.js';
// Per-module sealed store (Store v3 split). Each module (notes/todos/bookmarks/
// contacts/invoices/passwords/health/sharing) gets its own opaque sealed row at
// GET/PUT /store/<module>, so a mutation in one module never re-seals the others.
//
// Same optimistic-concurrency + debounced-save contract as the old monolith
// LLStore (which this replaces), factored so every module shares one proven
// flush/409/429 path. All crypto stays in window.Vault (canonical-JSON + suite
// envelope, §5.2/§6.1); the server only ever sees ciphertext + a version.

import { newId } from './sealed-store';
import { jsonHeaders } from './api';
import { mergeManifest, replaceRecords } from './manifest-merge';
import { jsonClone } from './clone';

/** How many 409 rebase attempts before we give up and surface an error. */
const MAX_CONFLICT_RETRIES = 5;

function isPlainObj(v) {
    return v !== null && typeof v === 'object' && ! Array.isArray(v);
}

/**
 * Copy `src` onto `target` IN PLACE, preserving the object/array identities that
 * components may have bound to (e.g. health binds this.fasts = data.healthFasts).
 * A 409 rebase produces a fresh merged object; applying it in place keeps those
 * bound references live instead of silently orphaning them.
 */
function applyInPlace(target, src) {
    for (const k of Object.keys(target)) if (! (k in src)) delete target[k];
    for (const k of Object.keys(src)) {
        const s = src[k];
        const t = target[k];
        if (Array.isArray(s) && Array.isArray(t)) replaceRecords(t, s);
        else if (isPlainObj(s) && isPlainObj(t)) applyInPlace(t, s);
        else target[k] = s;
    }
}

/**
 * @param {string} module  allowlisted module key (matches the server allowlist)
 * @param {() => object} blankFn  fresh empty shape for this module
 */
export function makeStore(module, blankFn) {
    const journal = offlineStore('module/' + module);
    return {
        module,
        data: null,
        version: 0,
        ready: false,
        loaded: false,
        offline: false,
        _timer: null,
        _generation: 0,
        _chain: null,
        _queued: false,
        _onError: null,
        _afterRebase: null,
        // The manifest we last loaded / committed. Our delta is derived against this
        // so a 409 can rebase (apply only our changes) onto the winning copy instead
        // of blindly overwriting it — otherwise a concurrent writer's records vanish.
        _base: null,

        newId() { return newId(); },
        _blank() { return blankFn(); },

        // Forward-compat: ensure every key of the blank shape exists on a manifest.
        _ensureShape(obj) {
            const blank = this._blank();
            for (const k of Object.keys(blank)) if (! (k in obj)) obj[k] = blank[k];
            return obj;
        },

        async _fetchManifest() {
            const d = await fetch('/store/' + module, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            }).then((r) => {
                if (!r.ok) throw new Error('module store unavailable: ' + module);
                return r.json();
            });
            if (!d || !Number.isSafeInteger(d.version) || d.version < 0 || (!d.ciphertext && d.version !== 0)) throw new Error('Invalid sealed module response');
            const data = d.ciphertext ? readRoot('module/' + module, window.Vault.openManifest(d.ciphertext)) : this._blank();
            return { version: d.version ?? 0, data: this._ensureShape(data) };
        },

        async load() {
            const generation = this._generation;
            const { version, data, base } = await journal.load(this, () => this._fetchManifest());
            if (generation !== this._generation) throw new Error('Store reset during load');
            this.version = version;
            this.data = data;
            this._base = jsonClone(base ?? this.data);
            this.loaded = true;
            this.ready = true;
            return this.data;
        },

        reset() {
            journal.reset(); this.offline = false;
            this._generation++; clearTimeout(this._timer); this._timer = null;
            this.data = null; this.version = 0; this.ready = false; this.loaded = false; this._base = null;
        },

        // Proactively pull the latest server manifest and merge our pending in-memory
        // delta onto it IN PLACE (bound refs stay live) — like the 409 rebase but
        // without a write. Used where a caller must observe another device's records
        // before acting (e.g. invoice numbering must see invoices issued elsewhere to
        // avoid a duplicate number). Best-effort: offline keeps the in-memory copy.
        async refresh() {
            const generation = this._generation;
            if (! this.loaded) return;
            try {
                const server = await this._fetchManifest();
                if (generation !== this._generation || server.version < this.version) return false;
                const merged = mergeManifest(this._base ?? server.data, this.data, server.data);
                applyInPlace(this.data, merged);
                if (this._afterRebase) this._afterRebase();
                this.version = server.version;
                // _base is the last COMMITTED state we merged onto = the server's
                // manifest, NOT the merged copy. Setting it to the merged copy would
                // bake our still-un-pushed delta into the base, so the next 409 rebase
                // would see no delta for those records and silently drop them.
                this._base = jsonClone(server.data);
                await journal.commit(server, {}).catch(() => {});
                return generation === this._generation;
            } catch (e) { /* offline / transient — keep the in-memory copy */ }
        },

        touch() { journal.touch(this); },

        // Seal + PUT with optimistic concurrency. On 409 we REBASE: fetch the winning
        // manifest and replay only our delta (base→data) onto it, then retry — up to
        // MAX_CONFLICT_RETRIES times. This preserves both writers' records instead of
        // last-writer-wins on the whole blob. On 429 honour Retry-After (does not
        // consume the conflict budget). Exhausting the budget surfaces an error;
        // never silently drops a change.
        flush() {
            const autoSave = !!this._timer;
            clearTimeout(this._timer); this._timer = null;
            if (!this.loaded) return Promise.resolve(false);
            if (autoSave && globalThis.navigator?.onLine === false) {
                journal.touch(this);
                return this._chain;
            }
            if (this._queued) return this._chain;
            this._queued = true;
            const generation = this._generation;
            this._chain = (this._chain || Promise.resolve()).then(() => {
                this._queued = false;
                return generation === this._generation && this.loaded && this._doFlush(generation, autoSave);
            });
            return this._chain;
        },

        async _doFlush(generation, autoSave) {
            let ok = false;
            try {
                let conflicts = 0;
                while (! ok && conflicts < MAX_CONFLICT_RETRIES) {
                    if (generation !== this._generation) return false;
                    // Snapshot exactly what we seal into this PUT. On success _base must
                    // become THIS snapshot — not the live this.data, which a component
                    // may have mutated during the await (records added mid-flight are not
                    // in the body). Advancing _base past what we actually sent would hide
                    // those mid-flight records from the next 409 delta and drop them.
                    const sent = jsonClone(this.data);
                    const ack = journal.checkpoint();
                    const body = JSON.stringify({ ciphertext: window.Vault.sealManifest({ scope: 'module/' + module, data: sent }), version: this.version });
                    const res = await fetch('/store/' + module, { method: 'PUT', headers: jsonHeaders(), body });
                    if (generation !== this._generation) return false;
                    if (res.ok) {
                        const result = await res.json();
                        if (generation !== this._generation) return false;
                        if (result.version !== this.version + 1) throw new Error('Invalid store acknowledgement');
                        this.version = result.version;
                        this._base = sent;
                        this.offline = false;
                        await journal.commit({ version: this.version, data: sent }, ack).catch(() => {});
                        ok = generation === this._generation;
                    } else if (res.status === 409) {
                        conflicts++;
                        const server = await this._fetchManifest();
                        if (generation !== this._generation) return false;
                        if (server.version <= this.version) throw new Error('Stale conflict response');
                        // Rebase our delta onto the winning manifest, then retry at
                        // the winning version. Apply in place so bound refs stay live.
                        const merged = mergeManifest(this._base ?? server.data, this.data, server.data);
                        applyInPlace(this.data, merged);
                        if (this._afterRebase) this._afterRebase();
                        this.version = server.version;
                        this._base = jsonClone(server.data);
                    } else if (res.status === 429) {
                        conflicts++;
                        const ra = parseInt(res.headers.get('Retry-After') || '', 10);
                        await new Promise((r) => setTimeout(r, Number.isFinite(ra) && ra > 0 ? ra * 1000 : 1500));
                    } else {
                        throw new Error('module store save failed: ' + module);
                    }
                }
                if (! ok) throw new Error('module store conflict budget exhausted: ' + module);
                return true;
            } catch (e) {
                if (generation !== this._generation) return false;
                if (autoSave && e instanceof TypeError) return journal.save(this);
                // Never swallow silently — a failed flush means an unpersisted change.
                console.error('[store] flush failed for module:', module);
                if (this._onError) this._onError();
                return false;
            }
        },
    };
}

/** The per-module blank shapes (each module's own sealed collection). */
export const MODULE_BLANKS = {
    company: () => ({ v: 3, profile: {} }),
    profile: () => ({ v: 3, avatar: null }),
    notes: () => ({ v: 3, notes: [] }),
    todos: () => ({ v: 3, todos: [], todoLists: [] }),
    bookmarks: () => ({ v: 3, bookmarks: [], bookmarkFolders: [] }),
    contacts: () => ({ v: 3, contacts: [] }),
    invoices: () => ({ v: 3, invoices: [], invoiceSeq: 0 }),
    passwords: () => ({ v: 3, secrets: [], secretFolders: [] }),
    health: () => ({ v: 3, healthEntries: [], healthProfile: null }),
    sharing: () => ({ v: 3, knownFingerprints: {} }),
    explore: () => ({ v: 3, tracks: [], couplings: {}, settings: { couplingTimeToleranceS: 3600, couplingDistanceToleranceM: 100 } }),
    mailkeys: () => ({ v: 3, keys: [] }),
    mailstate: () => ({ v: 3, read: [] }),
    calendar: () => ({ v: 3, calendars: [], events: [], settings: { birthdays: false, holidays: false } }),
};

/** Build the window-global registry of per-module stores. */
export function buildModuleStores() {
    const stores = {};
    for (const [name, blank] of Object.entries(MODULE_BLANKS)) stores[name] = makeStore(name, blank);
    return stores;
}
