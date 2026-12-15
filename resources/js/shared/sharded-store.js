import { createLanePool } from './concurrency.js';
import { offlineStore } from './offline-store.js';
import { readRoot } from './store-scope.js';
// Content-addressed sharded sealed-store engine (Store v3 §4.1/§4.2/§5.1).
//
// LLGalleryStore and LLFilesStore are the same engine: a small sealed ROOT
// pointer table plus content-addressed, id-BUCKETED record shards (bucket derived
// from the record id, not its array position → no cascade, cross-client stable),
// plus one or more sibling COLLECTION blobs (gallery: albums + people; files:
// fileFolders). A save re-seals only the buckets whose canonical-JSON hash
// changed, plus any changed collection blobs, plus the tiny root. No v1/v2 paths.
//
// makeShardedStore({ prefix, recordKey, collections }) returns a store object
// whose public surface is IDENTICAL to the hand-written stores it replaces:
//   .data .version .ready .loaded .load() .touch() .flush() .reset() .newId()
//   .shardRefs() ._onError ._shards ._shardBits ._blank()
//
// `collections` is a declarative array, e.g. for the gallery:
//   [{ key:'albums', rootRef:'albumsRef', rootKey:'albumsKey', rootHash:'albumsHash' },
//    { key:'people', rootRef:'peopleRef', rootKey:'peopleKey', rootHash:'peopleHash' }]
// and for files: [{ key:'fileFolders', rootRef:'foldersRef', rootKey:'foldersKey', rootHash:'foldersHash' }].
//
// All crypto stays in window.Vault (via the injected helpers), exactly as before.

import { csrfToken, jsonHeaders, getJson } from './api';
import { newId as _newId } from './sealed-store';
import { fetchDecryptWorker } from './blob-io';
import { padBlob } from './padme';
import { bucketize, shardHash, recommendedShardBits } from './shard';
import { canonicalJSON } from './canonical-json';
import { mergeArrayById, replaceRecords } from './manifest-merge';
import { jsonClone } from './clone';

// JSON-safe clone: structuredClone throws a DataCloneError on Alpine-reactive
// records (see shared/clone.js). The sharded root/collections are JSON by contract.
const clone = (v) => jsonClone(v);

export function makeShardedStore({ prefix, recordKey, collections }) {
    const journal = offlineStore('shard' + prefix);
    return {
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
        _shardBits: 0,
        _shards: [], // [{ ref, key, hash, count, bucket }] descriptors from the last load/save
        _collDesc: {}, // { <collection.key>: { ref, key, hash } | null } for each collection blob
        degraded: false, // true when load() found a shard blob missing (404 after retries)
        _missingShards: 0, // count of shards that failed to load in a degraded load
        _missingRefs: [], // refs of the missing shards (kept in the root for recovery)
        // Last loaded/committed record + collection set. A 409 rebase replays only
        // our delta (base -> current) onto the winning server records so a concurrent
        // writer's records in the SAME shard survive (merge-safety spec §2/§3b).
        _base: null,
        _committedRefs: [],

        _blank() {
            const b = { v: 3, [recordKey]: [] };
            for (const c of collections) b[c.key] = [];
            return b;
        },

        // Every live blob ref the reconcile MUST keep alive (§11): the record
        // shards AND every collection blob. A missing class here = data loss on
        // the next orphan sweep.
        shardRefs() {
            const refs = this._shards.map((s) => s.ref).filter(Boolean);
            for (const c of collections) {
                const d = this._collDesc[c.key];
                if (d?.ref) refs.push(d.ref);
            }
            return refs;
        },

        // Load a content-addressed collection blob → array (or []).
        async _loadCollection(ref, key, hash) {
            if (! ref) return [];
            const b = await fetchDecryptWorker(prefix + '/raw', ref, key);
            const arr = JSON.parse(new TextDecoder().decode(b));
            if (!Array.isArray(arr) || (hash && await shardHash(arr) !== hash)) throw new Error('Invalid sealed collection');
            return arr;
        },

        // Seal a collection array into its own content-addressed blob, reusing the
        // previous blob when the canonical bytes are unchanged. A REPLACED blob is
        // NOT deleted here — a concurrent writer (second tab / mobile) may still
        // reference it in its own root; eager deletion is what dangled a live root
        // and lost data. Superseded blobs are reclaimed by the grace-gated reconcile
        // (24h), by which time all writers have converged on one root.
        async _buildCollection(arr, prev) {
            if (! arr.length) return null;
            const hash = await shardHash(arr);
            if (prev && prev.hash === hash && prev.ref) return prev;
            const sealed = await this._sealBlob(new TextEncoder().encode(canonicalJSON(arr)));
            return { ref: sealed.ref, key: sealed.key, hash };
        },

        // Seal raw bytes into a padded, content-addressed blob → { ref, key }.
        async _sealBlob(bytes) {
            const enc = window.Vault.encryptContent(bytes, { name: 'shard.enc', mime: 'application/octet-stream' });
            const cipher = new File([await padBlob(enc.blob)], 'blob.enc', { type: 'application/octet-stream' });
            const fd = new FormData();
            fd.append('_token', csrfToken());
            fd.append('file', cipher, cipher.name);
            const res = await fetch(prefix + '/upload', { method: 'POST', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: fd });
            if (! res.ok) throw new Error('shard upload failed');
            return { ref: (await res.json()).id, key: enc.encFileKey };
        },

        newId() { return _newId(); },

        assertTransferData(data) {
            const names = [recordKey, ...collections.map(collection => collection.key)];
            if (!data || data.v !== 3 || names.some(name => !Array.isArray(data[name]))
                || Object.keys(data).some(name => name !== 'v' && !names.includes(name))) {
                throw new Error('Unsupported collection in portable store');
            }
        },

        _assertTransferPointers(root) {
            const fields = new Set(['v', 'suite', 'shardBits', 'shards', 'caps']);
            for (const { rootRef, rootKey, rootHash } of collections) {
                fields.add(rootRef);
                fields.add(rootKey);
                fields.add(rootHash);
                if (Boolean(root[rootRef]) !== Boolean(root[rootKey]) || root[rootHash] && !root[rootRef]) {
                    throw new Error('A sealed collection has incomplete pointers');
                }
            }
            if (Object.keys(root).some(field => !fields.has(field)) || root.caps && Object.keys(root.caps).length
                || root.shards.some(shard => !shard || !shard.ref || !shard.key
                    || Object.keys(shard).some(field => !['bucket', 'ref', 'key', 'hash', 'count'].includes(field)))) {
                throw new Error('Unsupported pointer or capability in sealed store');
            }
        },

        // Account transfer uses detached instances so reading history or
        // staging destination shards cannot mutate a live page's manifest.
        async readTransferRoot(snapshot) {
            const detached = makeShardedStore({ prefix, recordKey, collections });
            const state = await detached._fetchServerState(snapshot, root => detached._assertTransferPointers(root));
            if (detached.degraded) throw new Error('The saved snapshot contains unavailable shards');
            return state.data;
        },

        async prepareTransferRoot(data, guard, stageBlob) {
            this.assertTransferData(data);
            const detached = makeShardedStore({ prefix, recordKey, collections });
            detached._sealBlob = async bytes => {
                guard();
                const enc = window.Vault.encryptContent(bytes, { name: 'shard.enc', mime: 'application/octet-stream' });
                const ref = await stageBlob(prefix.slice(1), await padBlob(enc.blob));
                return { ref, key: enc.encFileKey };
            };
            const root = await detached._buildRoot(data);
            guard();
            return {
                ciphertext: window.Vault.sealManifest({ scope: 'shard' + prefix, data: root }),
                refs: detached.shardRefs(),
            };
        },

        // Fetch + decrypt the current server root into a plain state object WITHOUT
        // touching this.data — reused by load() and the 409 rebase. Sets the store's
        // shard descriptors + degraded flags (a load-like read). Returns
        // { version, data:{v,recordKey:[],<collections>}, shards, shardBits, collDesc }.
        async _fetchServerState(snapshot = null, verifyRoot = null) {
            const d = snapshot ?? await getJson(prefix + '/store');
            if (!Number.isSafeInteger(d?.version) || d.version < 0 || (!d.ciphertext && d.version !== 0)) throw new Error('Invalid sealed root response');
            const root = d.ciphertext ? readRoot('shard' + prefix, window.Vault.openManifest(d.ciphertext)) : this._blank();
            const state = { version: d.version ?? 0, data: this._blank(), shards: [], shardBits: 0, collDesc: {} };
            if (!d.ciphertext) return state;
            if (root.v !== 3 || !Array.isArray(root.shards)) throw new Error('Invalid sealed root');
            if (verifyRoot) verifyRoot(root);
            state.shardBits = root.shardBits ?? 0;
            this.degraded = false;
            this._missingShards = 0;
            this._missingRefs = [];
            // Load + decrypt every record shard in parallel (immutable blob cache makes
            // repeats instant). A 404 is RETRIED first: shards live on eventually-
            // consistent object storage (B2) where a fresh write can 404 briefly —
            // treating that as permanent would erase live data. Only after retries do
            // we mark `degraded` and keep the missing shard's descriptor (no self-
            // erasing rewrite). Any OTHER failure THROWS (may recover; a partial set
            // would lose data for good).
            // Only reuse committed slices. Never substitute live records containing
            // pending edits for the server copy used as a three-way merge base.
            const buckets = bucketize(this._base?.[recordKey] ?? [], state.shardBits);
            const previous = new Map(this._shards.map(s => [s.ref, s]));
            const fetchShard = async (s) => {
                const cached = buckets.get(s.bucket);
                const prev = previous.get(s.ref);
                if (cached && s.hash && prev?.hash === s.hash && canonicalJSON(prev.key) === canonicalJSON(s.key)
                    && await shardHash(cached) === s.hash) return clone(cached);
                for (let attempt = 0; ; attempt++) {
                    try {
                        const b = await fetchDecryptWorker(prefix + '/raw', s.ref, s.key);
                        const records = JSON.parse(new TextDecoder().decode(b));
                        if (!Array.isArray(records) || (s.hash && await shardHash(records) !== s.hash)) throw new Error('Invalid sealed shard');
                        return records;
                    } catch (e) {
                        if (e && e.status === 404) {
                            if (attempt < 3) { await new Promise((r) => setTimeout(r, 500 * 2 ** attempt)); continue; }
                            this.degraded = true; this._missingShards++; this._missingRefs.push(s.ref);
                            return null;
                        }
                        throw e;
                    }
                }
            };
            const fetchLane = createLanePool(6);
            const parts = await Promise.all(root.shards.map((s) => fetchLane(() => fetchShard(s))));
            const records = [];
            for (const arr of parts) if (Array.isArray(arr)) records.push(...arr);
            state.data[recordKey] = records;
            for (const c of collections) {
                const cached = this._base?.[c.key];
                const hash = root[c.rootHash];
                const prev = this._collDesc[c.key];
                state.data[c.key] = cached && hash && prev && prev.ref === root[c.rootRef]
                    && canonicalJSON(prev.key) === canonicalJSON(root[c.rootKey]) && await shardHash(cached) === hash
                    ? clone(cached) : await this._loadCollection(root[c.rootRef], root[c.rootKey], hash);
                state.collDesc[c.key] = root[c.rootRef] ? { ref: root[c.rootRef], key: root[c.rootKey], hash: root[c.rootHash] } : null;
            }
            state.shards = root.shards.map((s) => ({ ...s }));
            return state;
        },

        // A snapshot of the record + collection slices of `src`, used as the rebase
        // base. The base must reflect what is actually COMMITTED (what we sent, or the
        // server's copy) — never the live this.data, which may hold un-pushed edits.
        _snapshotFrom(src) {
            const base = { [recordKey]: clone(src?.[recordKey] ?? []) };
            for (const c of collections) base[c.key] = clone(src?.[c.key] ?? []);
            return base;
        },

        _snapshotBase() {
            return this._snapshotFrom(this.data);
        },

        async load() {
            const generation = this._generation;
            const s = await journal.load(this, () => this._fetchServerState());
            if (generation !== this._generation) throw new Error('Store reset during load');
            this.version = s.version;
            this._shardBits = s.shardBits;
            this._shards = s.shards;
            this._collDesc = s.collDesc;
            this.data = s.data;
            this._base = this._snapshotFrom(s.base ?? this.data);
            this._committedRefs = this.shardRefs();
            this.loaded = true;
            this.ready = true;
            return this.data;
        },

        reset() {
            journal.reset(); this.offline = false;
            this._generation++; clearTimeout(this._timer); this._timer = null;
            this.data = null; this.version = 0; this.ready = false; this.loaded = false;
            this._shards = []; this._collDesc = {}; this._shardBits = 0; this._base = null; this._committedRefs = [];
            this.degraded = false; this._missingShards = 0; this._missingRefs = [];
        },

        // Proactively pull the latest server records and rebase our pending in-memory
        // delta onto them IN PLACE (bound refs stay live) — like the 409 rebase but
        // without a write. Used where a caller must observe another device's records
        // before acting (e.g. invoice numbering must see invoices issued elsewhere to
        // avoid a duplicate number). Best-effort + non-destructive: offline keeps the
        // in-memory copy; a degraded (missing-shard) server view is never merged.
        async refresh() {
            const generation = this._generation;
            if (! this.loaded || this.degraded) return;
            let s;
            try { s = await this._fetchServerState(); } catch (e) { return; }
            if (generation !== this._generation || this.degraded || s.version < this.version) return; // a shard went missing — freeze, don't merge a partial view
            const base = this._base ?? this._snapshotBase();
            const recs = mergeArrayById(base[recordKey] ?? [], this.data[recordKey] || [], s.data[recordKey] || []);
            replaceRecords(this.data[recordKey], recs);
            for (const c of collections) {
                const m = mergeArrayById(base[c.key] ?? [], this.data[c.key] || [], s.data[c.key] || []);
                replaceRecords(this.data[c.key] ||= [], m);
            }
            this.version = s.version;
            this._shardBits = s.shardBits; this._shards = s.shards; this._collDesc = s.collDesc;
            // The committed state we rebased onto is the SERVER's, not our merged copy;
            // baking our still-un-pushed delta into _base would hide it from the next
            // 409 rebase and drop it.
            this._base = this._snapshotFrom(s.data);
            this._committedRefs = this.shardRefs();
            await journal.commit(s, {}).catch(() => {});
            if (generation !== this._generation) return false;
            if (this._afterRebase) this._afterRebase();
            return true;
        },

        touch() { journal.touch(this); },

        // Serialised, awaitable, COALESCING save. Callers can `await flush()` and be
        // sure the CURRENT data was persisted. While a save is in flight, extra
        // flush() calls collapse into a single queued save (each _doFlush always
        // seals the latest in-memory data), so a burst of edits doesn't queue dozens
        // of racing PUTs that fight over the version counter and exhaust the 409
        // retry budget.
        flush() {
            const autoSave = !!this._timer;
            clearTimeout(this._timer); this._timer = null;
            if (autoSave && globalThis.navigator?.onLine === false) {
                journal.touch(this);
                return this._chain ?? Promise.resolve(false);
            }
            if (! this.loaded) return Promise.resolve(false);
            if (this._queued) return this._chain; // a save is already scheduled after the running one
            const generation = this._generation;
            this._queued = true;
            this._chain = (this._chain || Promise.resolve())
                .catch(() => {})
                .then(() => { this._queued = false; return generation === this._generation && this.loaded && !this.degraded && this._doFlush(0, generation, autoSave); })
                .catch(() => false);
            return this._chain;
        },

        // Split records into shards, (re-)seal only the ones whose contents changed,
        // free shards that vanished, and return the small root manifest. Buckets stay
        // stable for the common cases (append new / edit in place); only a mid-array
        // purge or a bits change cascades, which is rare.
        async _buildRoot(snapshot = this._snapshotBase()) {
            const generation = this._generation;
            const records = snapshot[recordKey] || [];
            // Grow buckets to keep the mean shard small; a bits change re-buckets the
            // whole set (one-time, free under clean slate).
            const shardBits = recommendedShardBits(records.length);
            const rebucket = shardBits !== this._shardBits;
            const buckets = bucketize(records, shardBits); // Map<bucket, id-sorted records>
            const prevByBucket = new Map(this._shards.map((s) => [s.bucket, s]));

            const descriptors = [];
            for (const [bucket, recs] of buckets) {
                const hash = await shardHash(recs);
                if (generation !== this._generation) throw new Error('Store reset');
                const prev = rebucket ? null : prevByBucket.get(bucket);
                if (prev && prev.hash === hash && prev.ref) {
                    descriptors.push({ ...prev, count: recs.length }); // unchanged → reuse blob
                } else {
                    const sealed = await this._sealBlob(new TextEncoder().encode(canonicalJSON(recs)));
                    descriptors.push({ ref: sealed.ref, key: sealed.key, hash, count: recs.length, bucket });
                }
            }
            // A shard blob replaced by this save is deliberately NOT deleted here.
            // Eager deletion is the race that lost data: a concurrent writer (second
            // tab / mobile) may still reference this exact shard ref in its own root,
            // and deleting it dangles that root → 404 → corrupt index. Superseded
            // shards become orphans reclaimed by the grace-gated reconcile (24h),
            // long after every writer has converged on one root.
            if (generation !== this._generation) throw new Error('Store reset');
            this._shards = descriptors;
            this._shardBits = shardBits;

            const root = {
                v: 3,
                suite: 1,
                shardBits,
                shards: descriptors.map(({ ref, key, hash, count, bucket }) => ({ ref, key, hash, count, bucket })),
                caps: {},
            };

            // Each collection as its own content-addressed collection blob.
            for (const c of collections) {
                const desc = await this._buildCollection(snapshot[c.key] || [], this._collDesc[c.key]);
                if (generation !== this._generation) throw new Error('Store reset');
                this._collDesc[c.key] = desc;
                if (desc) { root[c.rootRef] = desc.ref; root[c.rootKey] = desc.key; root[c.rootHash] = desc.hash; }
            }
            return root;
        },

        async _doFlush(retry = 0, generation = this._generation, autoSave = false) {
            if (generation !== this._generation) return false;
            if (! this.loaded || ! this.data) return;
            try {
                // Snapshot the slices that go into this root BEFORE any await. A record
                // added to this.data while _buildRoot / the PUT is in flight is not in
                // the root we send, so it must stay OUT of _base — otherwise the next
                // 409 rebase sees no delta for it and drops it.
                const sent = this._snapshotFrom(this.data);
                const ack = journal.checkpoint();
                const root = await this._buildRoot(sent);
                if (generation !== this._generation) return false;
                // Send the shard/collection blob refs the new root points at. The
                // server rejects (422) a root referencing a blob with no ledger row —
                // the integrity guard that makes a dangling-shard save impossible. The
                // refs are non-secret UUIDs (already in the ledger / raw URLs), so this
                // leaks nothing about content.
                const body = JSON.stringify({
                    ciphertext: window.Vault.sealManifest({ scope: 'shard' + prefix, data: root }),
                    version: this.version,
                    shards: this.shardRefs(),
                });
                const res = await fetch(prefix + '/store', { method: 'PUT', headers: jsonHeaders(), body });
                if (generation !== this._generation) return false;
                if (res.status === 409) {
                    // A concurrent writer advanced the version. REBASE: fetch the winning
                    // records and replay ONLY our delta (base -> current) onto them, per
                    // record id — so a concurrent writer's records in the SAME shard
                    // survive instead of being overwritten by our stale in-memory copy
                    // (merge-safety spec §2/§3b). Merge in place to keep bound refs live.
                    const server = await this._fetchServerState();
                    if (generation !== this._generation) return false;
                    if (server.version <= this.version) throw new Error('Stale conflict response');
                    // If the winning root is missing a shard (404), its record set is
                    // INCOMPLETE — merging + re-sealing would drop those records. Abort
                    // and surface: writes stay frozen until the blob is restored.
                    if (this.degraded) throw new Error('store save conflict (degraded)');
                    const merged = mergeArrayById(this._base?.[recordKey] ?? [], this.data[recordKey] || [], server.data[recordKey] || []);
                    replaceRecords(this.data[recordKey], merged);
                    for (const c of collections) {
                        if (! Array.isArray(this.data[c.key])) this.data[c.key] = [];
                        const mc = mergeArrayById(this._base?.[c.key] ?? [], this.data[c.key], server.data[c.key] || []);
                        replaceRecords(this.data[c.key], mc);
                    }
                    this.version = server.version;
                    this._base = this._snapshotFrom(server.data);
                    this._shards = server.shards;
                    this._shardBits = server.shardBits;
                    this._collDesc = server.collDesc;
                    this._committedRefs = this.shardRefs();
                    // The in-place splice replaced every record object with a fresh clone;
                    // let a component re-resolve any element it holds by reference (e.g. an
                    // open editor's this.current) so edits after the rebase aren't lost.
                    if (this._afterRebase) this._afterRebase();
                    if (retry < 8) { await new Promise((r) => setTimeout(r, Math.min(120 * 2 ** retry, 2000))); return this._doFlush(retry + 1, generation, autoSave); }
                    throw new Error('store save conflict');
                } else if (res.status === 429 && retry < 8) {
                    // Rate limited (e.g. a bulk empty-trash saturated the window). Back
                    // off and retry rather than dropping the save — otherwise a
                    // destructive edit like clearing the trash is silently lost and the
                    // now-deleted blobs 404 on the next load.
                    const ra = parseInt(res.headers.get('Retry-After') || '', 10);
                    await new Promise((r) => setTimeout(r, Number.isFinite(ra) && ra > 0 ? ra * 1000 : Math.min(500 * 2 ** retry, 8000)));
                    return this._doFlush(retry + 1, generation, autoSave);
                } else if (res.ok) {
                    const result = await res.json();
                    if (generation !== this._generation) return false;
                    if (result.version !== this.version + 1) throw new Error('Invalid store acknowledgement');
                    this.version = result.version;
                    // Committed: the base is exactly what we SENT (captured pre-await),
                    // not the live this.data — see the `sent` snapshot above.
                    this._base = sent;
                    this._committedRefs = this.shardRefs();
                    this.offline = false;
                    await journal.commit({
                        version: this.version, data: { v: 3, ...sent }, shards: this._shards,
                        shardBits: this._shardBits, collDesc: this._collDesc,
                    }, ack).catch(() => {});
                    return generation === this._generation;
                } else {
                    throw new Error('store save failed');
                }
            } catch (e) {
                if (generation !== this._generation) return false;
                if (autoSave && e instanceof TypeError) return journal.save(this);
                if (this._onError) this._onError();
                throw e;
            }
        },
    };
}
