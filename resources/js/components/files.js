import { adaptiveConcurrency, createLanePool } from '../shared/concurrency';
import { recipientDialog, resolveRecipient } from '../shared/share-recipient';
import { needsMultipart, uploadEncryptedParts } from '../shared/multipart-upload';
import { shareKeys, sealLabel } from '../shared/share-password';
// Files module (nestable ZK file browser). Extracted from app.js.
import { apiRequest, jsonHeaders, postForm, getJson } from '../shared/api';
import { jsonClone } from '../shared/clone';
import { Vault, VaultShareCrypto } from '../vault';
import { mergeManifest } from '../shared/manifest-merge';
import { fetchDecrypt, fetchBlobBuffer, queueBlobDelete } from '../shared/blob-io';
import { collectSubtree, folderArchive } from './files-subtree';
import { parseTags, addTags, removeTagFrom, popTag } from '../shared/tag-chips';
import { padBlob, padmeSize } from '../shared/padme';
import { saveBlobAs, formatDate } from '../shared/dom';
import { fileCategory, CATEGORY_ICON, categoryTint, fileTypeLabel, FOLDER_TINT, formatBytes } from '../shared/file-categories';
import { exportToPaperless } from '../shared/paperless-export';
import { extractDocText } from '../shared/doc-text';
import { loadCodeMirror, cmModule } from '../shared/lazy-loaders';

// Heroicon path for the folder chip glyph (24-outline folder).
const FOLDER_ICON_PATH = 'M2.25 12.75V12A2.25 2.25 0 014.5 9.75h15A2.25 2.25 0 0121.75 12v.75m-8.69-6.44l-2.12-2.12a1.5 1.5 0 00-1.061-.44H4.5A2.25 2.25 0 002.25 6v12a2.25 2.25 0 002.25 2.25h15A2.25 2.25 0 0021.75 18V9a2.25 2.25 0 00-2.25-2.25h-5.379a1.5 1.5 0 01-1.06-.44z';

// Files-only module state (fulltext search cache + reconcile dedupe).
let fileText = Object.create(null);
let _filesReconAt = 0;
const uploadLane = createLanePool(adaptiveConcurrency());
const largeUploadLane = createLanePool(adaptiveConcurrency(2));
const indexLane = createLanePool(1);
const AUTO_INDEX_LIMIT = 64 * 1024 * 1024;

export default (config = {}, labels = {}) => ({
    state: 'boot', // boot | locked | unconfigured | ready | error
    extractProgress: null, // {done,total} while text extraction runs, else null
    _extracting: false,
    _contentReady: 0,    // reactive tick: bumped as content decrypts so search re-runs
    _warming: false,
    _contentWarmed: false,
    // Points at the shared opaque store's file arrays once loaded; the tree is
    // plaintext inside the sealed blob, so mutations edit these in place.
    manifest: { v: 1, folders: [], files: [] },
    version: 0,
    cwd: null,
    query: '',
    _q: '',            // debounced search term the row filter actually uses
    _searchTimer: null,
    sortDir: 'asc',
    sortKey: 'name', // name | size | date
    layout: (typeof localStorage !== 'undefined' && localStorage.getItem('ll-files-layout')) || 'list', // list | grid
    renaming: null,   // item id currently renamed inline
    renameValue: '',
    moveRefs: [],     // [{kind, id}] for the move modal
    moveTarget: '',
    moveOpen: false,
    deleteRefs: [],   // [{kind, id, name}]
    deleteOpen: false,
    selected: [],     // ['kind:id', …]
    tagsRef: null,    // {kind, id} being tagged
    tagsOpen: false,
    tagsValue: '',
    // Badge-chip tag editing (files doesn't use the zkModule mixin, so the helpers
    // live here). tagsValue stays the source of truth (comma-joined), read/written as
    // chips; saveTags() still reads tagsValue unchanged.
    tagDraft: '',
    tagList() { return parseTags(this.tagsValue); }, // method (see zk-module tagList note)
    commitTag() { this.tagsValue = addTags(this.tagsValue, this.tagDraft); this.tagDraft = ''; },
    onTagInput() { if ((this.tagDraft || '').includes(',')) this.commitTag(); },
    tagBackspace() { if ((this.tagDraft || '') === '') this.tagsValue = popTag(this.tagsValue); },
    removeTag(tag) { this.tagsValue = removeTagFrom(this.tagsValue, tag); },
    activeTag: '',
    view: 'files', // files | favorites | recent | trash
    newFolderName: '',
    newFolderModal: false,
    newFolderShared: false,
    infoOpen: false,
    infoRow: null,
    infoNote: '',
    migrateOpen: false,
    migrateRow: null,
    migrateDelete: true,
    migrateBusy: false,
    dragItem: null, // {kind, id} being dragged into a folder
    uploads: [], // per-file upload tray: [{ name, state, progress, error }]
    uploadBatches: 0, // concurrent uploadItems() runs still in flight
    dl: { active: false, done: 0, total: 0 },
    busy: 0, // in-flight file operations (sync/save/trash/delete/move/…); drives the spinner badge
    error: '',

    // ---- Shared folders (ZK cross-user, mirrors passwords.js sharedVaults) ----
    sharedFolders: [],      // [{id, vaultId, name, role, version}]
    sharedTree: {},          // {vaultId: {folders: [], files: []}}
    _folderKeys: {},         // vaultId → Uint8Array VK_folder (in-memory only, never persisted)
    _folderVersion: {},      // vaultId → optimistic-lock version
    _folderBase: {},         // vaultId → last loaded/committed manifest {name, folders, files} (rebase base)
    pendingFolderInvites: [], // [{vault_id, member_id, role, wrapped_vault_key}]
    activeShared: null,      // vaultId currently browsed, or null for personal

    // ---- Shared-folder management state (mirrors passwords.js) ----
    shareFolderDialog: recipientDialog(),
    managingFolderVaultId: null,       // vault id open in the folder-members panel
    managingFolderVaultMembers: [],    // [{id, user_id, role, status, recipient_fingerprint, public_key}]
    managingFolderVaultLoading: false,
    rotatingFolderKeys: false,

    // ---- Unified share dialog (People + Link, single entry point) ----
    unifiedShare: { open: false, row: null, isFolder: false, vaultId: null, tab: 'people' },

    // Track an async file operation so the UI can show a "working" spinner badge
    // for every mutation (the user gets feedback even for a slow permanent delete).
    _track(p) {
        this.busy++;
        return Promise.resolve(p).finally(() => { this.busy = Math.max(0, this.busy - 1); });
    },
    dragging: false,
    viewer: { open: false, kind: 'none', src: '', row: null, saving: false, saved: false },
    editorView: null,
    editorLang: '',
    langComp: null,
    languageOptions: [], // populated when the editor (CodeMirror) is loaded on first open

    async init() {
        this.initDropzone();
        // Switching view clears any selection, so a stale pick doesn't keep the
        // bulk bar / select-all checkbox active.
        this.$watch('view', () => { this.selected = []; });
        // Zero-knowledge gate: the tree lives in the shared opaque store, which can
        // only be opened with an unlocked vault. load() waits for the vault + store.
        await this.load();
        this.$watch('$store.vault.unlocked', (on) => {
            if (on && this.state !== 'ready') this.load();
            if (! on) {
                this.state = 'locked';
                this.closeViewer();
                clearTimeout(this._searchTimer);
                fileText = Object.create(null);
                this.uploads = [];
                this.uploadBatches = 0;
                this.extractProgress = null;
                this._extracting = false;
                this._contentWarmed = false;
                this.manifest = { v: 1, folders: [], files: [] };
                this.query = this._q = this.tagDraft = this.tagsValue = this.renameValue = '';
                this.deleteRefs = [];
                this.selected = [];
                window.LLFilesStore.reset();
            }
        });
        // Shared folders: watch state transitions to 'ready' (e.g. manual unlock).
        // Also call directly when Trusted-Device auto-unlock sets state before the
        // watcher is registered (mirrors the passwords.js v1.504.31 bugfix).
        this.$watch('state', (s) => { if (s === 'ready') this._loadSharedFolders(); });
        if (this.state === 'ready') this._loadSharedFolders();
    },

    initDropzone() {
        let depth = 0;
        window.addEventListener('dragenter', (e) => {
            if (e.dataTransfer?.types?.includes('Files')) { depth++; this.dragging = true; }
        });
        window.addEventListener('dragleave', () => { depth = Math.max(0, depth - 1); if (! depth) this.dragging = false; });
        window.addEventListener('drop', () => { depth = 0; this.dragging = false; });
    },

    async drop(event) {
        this.dragging = false;
        if (this.state !== 'ready') return;
        const session = fileText, folder = this.cwd, shared = this.activeShared;
        const items = event.dataTransfer.items;
        let files = [];

        // Prefer the entries API so dropped folders (and subfolders) are walked.
        if (items && items.length && items[0].webkitGetAsEntry) {
            const entries = [...items].map((i) => i.webkitGetAsEntry()).filter(Boolean);
            for (const entry of entries) {
                await this.walkEntry(entry, '', files);
            }
        } else {
            files = [...event.dataTransfer.files].map((f) => ({ file: f, path: f.name }));
        }
        if (session !== fileText || this.state !== 'ready') return;
        if (folder !== this.cwd || shared !== this.activeShared) { window.llToast?.(labels.uploadFailed); return; }
        await this.uploadItems(files);
    },

    async walkEntry(entry, prefix, out) {
        if (entry.isFile) {
            const f = await new Promise((res) => entry.file(res, () => res(null)));
            if (f) {
                out.push({ file: f, path: prefix + f.name });
            } else {
                // Surface an unreadable dropped file instead of silently dropping it.
                out.push({ path: prefix + entry.name, file: null });
            }
            return;
        }
        // Read ALL child entries first (a tight readEntries loop, no per-file
        // await in between): the DirectoryReader gets invalidated on large
        // folders if you pause to read files between batches, which truncated
        // big drops (~stopped after a few dozen files). Then recurse.
        const reader = entry.createReader();
        const children = [];
        for (;;) {
            const batch = await new Promise((res) => reader.readEntries(res, () => res(null)));
            if (!batch) { out.push({ path: prefix + entry.name, file: null }); break; }
            if (! batch.length) break;
            children.push(...batch);
        }
        for (const child of children) {
            await this.walkEntry(child, prefix + entry.name + '/', out);
        }
    },

    // Open the shared opaque store (waits for the vault) and point the in-memory
    // manifest at its file arrays. The tree is already plaintext inside the sealed
    // blob — no per-row decrypt — so the UI works on it directly and every mutation
    // edits these arrays in place, then a debounced sealed save persists the whole
    // workspace. Mutations must splice in place, never reassign the arrays, so the
    // reference into window.LLFilesStore.data stays intact (see _spliceWhere).
    //
    // Store v3: Files owns its own sharded store (window.LLFilesStore), NOT the
    // per-module store. bootStore() (shared/zk-module) boots a MODULE store, so
    // it can't be used here — this local gate waits for the vault then lazily
    // loads the files store.
    async _bootFilesStore() {
        while (! this.$store.vault.ready) { await new Promise((r) => setTimeout(r, 20)); }
        if (! this.$store.vault.unlocked) return false;
        if (! window.LLFilesStore.loaded) await window.LLFilesStore.load();
        return true;
    },
    async load() {
        this.state = 'boot';
        try {
            if (! await this._bootFilesStore()) { this.state = 'locked'; return; }
        } catch (e) { this.state = 'error'; return; }
        this.manifest.folders = window.LLFilesStore.data.fileFolders;
        this.manifest.files = window.LLFilesStore.data.files;
        this.state = 'ready';
        this.refreshUsage();
        // Read-only guard when a record shard blob is missing (see gallery.js):
        // skip reconcile (writes/reclaims) so nothing further is lost; the store's
        // flush() is frozen. Surviving files render. A clean reload clears it.
        if (window.LLFilesStore.degraded) {
            window.llToast?.((labels.indexDegraded || ':n item(s) could not be loaded (a storage blob is missing). Files are read-only until this is resolved — nothing was deleted.')
                .replace(':n', window.LLFilesStore._missingShards || 1));
            return;
        }
        // Tell the server which blobs the manifest still references so it can
        // reclaim the quota held by any it no longer does (grace-gated).
        this.reconcileBlobs();
        // Only resume work explicitly scheduled in the sealed manifest.
        for (const f of this.manifest.files) {
            if (f.textPending && f.textPending === f.blob && !f.trashed && this._textCapable(f)) this._queueExtract(f);
        }
    },

    // Current storage usage (the server can only report opaque blob bytes vs quota).
    refreshUsage() {
        return this._track((async () => {
            try {
                const res = await fetch(config.usageUrl, { cache: 'no-store', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                if (res.ok) this.usage = await res.json();
            } catch (e) { /* keep the last value */ }
        })());
    },

    // Remove matching elements from an array IN PLACE, so the shared reference
    // into window.LLFilesStore.data (which the sealed save reads) is never detached.
    _spliceWhere(arr, pred) {
        for (let i = arr.length - 1; i >= 0; i--) if (pred(arr[i])) arr.splice(i, 1);
    },

    // Best-effort reclaim of content blobs the manifest no longer references
    // (permanent delete / version-cap overflow / edit swap). The server verifies
    // ownership; a still-referenced blob is never passed here.
    _freeBlobs(blobs) {
        const uniq = [...new Set((blobs || []).filter(Boolean))];
        if (! uniq.length) return;
        // Paced + 429-retried so emptying a large trash reclaims every blob's
        // bytes instead of tripping the rate limit and silently dropping them.
        Promise.all(uniq.map((blob) => queueBlobDelete(`${config.blobBase}/${blob}`, config.token)))
            .then(() => this.refreshUsage());
        this.refreshUsage();
    },

    // Best-effort reclaim of blobs stored inside a shared folder vault.
    // Shared blobs live at /vaults/{vaultId}/blobs/{blob}, not config.blobBase.
    _sharedFreeBlobs(vaultId, blobs) {
        const uniq = [...new Set((blobs || []).filter(Boolean))];
        if (! uniq.length) return;
        Promise.all(uniq.map((blob) => queueBlobDelete(`/vaults/${vaultId}/blobs/${blob}`, config.token)))
            .then(() => this.refreshUsage());
        this.refreshUsage();
    },

    // Send the manifest's full live blob set so the server frees the rest of the
    // user's quota ledger. Debounced; runs on load (self-heals quota each visit).
    _reconcileTimer: null,
    reconcileBlobs() {
        clearTimeout(this._reconcileTimer);
        this._reconcileTimer = setTimeout(() => this._reconcileNow(), 1500);
    },
    async _reconcileNow() {
        if (this.state !== 'ready') return;
        // Dedupe across component mounts (Files page + contacts avatar picker).
        if (Date.now() - _filesReconAt < 60000) return;
        _filesReconAt = Date.now();
        const blobs = [];
        for (const f of this.manifest.files) {
            if (f.blob) blobs.push(f.blob);
            if (f.textRef) blobs.push(f.textRef); // extracted-text index blob
            if (f.embRef) blobs.push(f.embRef);  // image CLIP-embedding blob
            for (const v of f.versions ?? []) if (v.blob) blobs.push(v.blob);
        }
        // The record shards + fileFolders collection blob hold the files index
        // itself — keep them too, or the sweep would orphan the whole index (§11:
        // reconcile live-set MUST cover every ref class — a missing ref = data loss).
        for (const ref of window.LLFilesStore.shardRefs()) blobs.push(ref);
        try {
            const res = await fetch(config.reconcileUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': config.token },
                body: JSON.stringify({ blobs: [...new Set(blobs)], allow_empty: 1 }),
            });
            if (res.ok) this.usage = await res.json();
        } catch (e) { /* best effort */ }
    },

    // Reconcile blobs for a shared folder after a permanent delete.
    // Mirrors _reconcileNow but targets /vaults/{vaultId}/blobs/reconcile.
    async _sharedReconcileNow(vaultId) {
        const tree = this.sharedTree[vaultId];
        if (! tree) return;
        const blobs = [];
        for (const f of tree.files) {
            if (f.blob) blobs.push(f.blob);
            if (f.textRef) blobs.push(f.textRef);
            if (f.embRef) blobs.push(f.embRef);
            for (const v of f.versions ?? []) if (v.blob) blobs.push(v.blob);
        }
        try {
            await fetch(`/vaults/${vaultId}/blobs/reconcile`, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': config.token },
                body: JSON.stringify({ blobs: [...new Set(blobs)], allow_empty: 1 }),
            });
        } catch (_e) { /* best effort */ }
    },

    /* ---- Shared-context helpers ---- */

    // Enter a shared folder vault context: set activeShared, reset cwd and view.
    selectSharedFolder(vaultId) {
        this.activeShared = vaultId;
        this.cwd = null;
        this.view = 'files';
        this.selected = [];
    },

    // True when the user is currently browsing a shared folder (not personal).
    _isSharedContext() { return this.activeShared !== null; },

    // True when the current context allows write operations.
    // Personal context is always writable; shared context requires role ≥ edit.
    _canEditActive() {
        if (! this._isSharedContext()) return true;
        const sf = this.sharedFolders.find((f) => f.vaultId === this.activeShared);
        return sf ? sf.role === 'edit' || sf.role === 'manage' : false;
    },

    // True when the active shared folder allows management (invite/remove/delete).
    _canManageActive() {
        if (! this._isSharedContext()) return true;
        const sf = this.sharedFolders.find((f) => f.vaultId === this.activeShared);
        return sf ? sf.role === 'manage' : false;
    },

    // Active folder/file arrays: personal manifest or shared tree depending on context.
    _activeFolders() {
        return this._isSharedContext()
            ? (this.sharedTree[this.activeShared]?.folders ?? [])
            : this.manifest.folders;
    },
    _activeFiles() {
        return this._isSharedContext()
            ? (this.sharedTree[this.activeShared]?.files ?? [])
            : this.manifest.files;
    },

    /* ---- Shared folders (ZK cross-user, mirrors passwords.js _loadSharedVaults / _saveVault) ----
       Role mapping: server uses viewer/editor/manager; client uses read/edit/manage. */
    _serverToClientRole(r) {
        const map = { viewer: 'read', editor: 'edit', manager: 'manage' };
        return map[r] || 'read';
    },
    _clientToServerRole(r) {
        const map = { read: 'viewer', edit: 'editor', manage: 'manager' };
        return map[r] || 'viewer';
    },

    async _loadSharedFolders() {
        if (! this.$store.vault.unlocked) return;
        try {
            const ids = await Vault.ensureIdentityKeys();
            const rows = await getJson('/vaults?kind=folder').catch(() => []);
            const all = Array.isArray(rows) ? rows : [];
            const active = [];
            this.pendingFolderInvites = all
                .filter((m) => m.status === 'pending')
                .map((m) => ({ vault_id: m.vault_id, member_id: m.id, role: m.role, wrapped_vault_key: m.wrapped_vault_key }));
            for (const m of all) {
                if (m.status === 'pending') continue;
                if (m.status !== 'active') continue;
                try {
                    const vkB64 = await VaultShareCrypto.unwrapVaultKey(m.wrapped_vault_key, ids.sk, ids.mlkemSeed);
                    // atob decodes standard base64 (ORIGINAL variant), matching vault.js's
                    // base64_variants.ORIGINAL encoding. unb64 is not exported from vault.js.
                    const vk = Uint8Array.from(atob(vkB64), (c) => c.charCodeAt(0));
                    // Cache the raw key bytes for write operations (in-memory only).
                    this._folderKeys[m.vault_id] = vk;
                    // If this vault is ALREADY loaded, PRESERVE its live in-memory tree +
                    // version + rebase base. A blind re-fetch+overwrite here (this can be
                    // called again from acceptFolderInvite / removeFolderMember / a save
                    // give-up) would clobber a user's unsaved edits and detach an in-flight
                    // upload batch's captured array refs. Carry its existing sidebar entry
                    // forward so the list is never collapsed to just the newly-loaded ones.
                    const existing = this.sharedFolders.find((sf) => sf.vaultId === m.vault_id);
                    if (existing && this.sharedTree[m.vault_id]) {
                        active.push({ ...existing, role: this._serverToClientRole(m.role), owned: m.owner === true });
                        continue;
                    }
                    const store = await getJson('/vaults/' + m.vault_id + '/store');
                    let manifest = { name: '', folders: [], files: [] };
                    if (store.sealed_manifest) {
                        manifest = await VaultShareCrypto.openVaultManifest(store.sealed_manifest, vk);
                    }
                    this._folderVersion[m.vault_id] = store.version || 0;
                    this.sharedTree[m.vault_id] = { folders: manifest.folders || [], files: manifest.files || [] };
                    // Rebase base: a 409 replays only our delta onto the winning copy.
                    this._folderBase[m.vault_id] = jsonClone({ name: manifest.name || '', folders: this.sharedTree[m.vault_id].folders, files: this.sharedTree[m.vault_id].files });
                    active.push({
                        id: m.vault_id,
                        vaultId: m.vault_id,
                        name: manifest.name || '',
                        role: this._serverToClientRole(m.role),
                        owned: m.owner === true, // caller is the vault owner (drives owner-only convert-to-private)
                        version: store.version || 0,
                    });
                } catch (e) {
                    console.warn('[shared folder] failed to load vault', m.vault_id, e);
                }
            }
            this.sharedFolders = active;
        } catch (e) {
            console.warn('[shared folders] load aborted', e);
        }
    },

    // Seal and PUT the shared folder manifest with optimistic concurrency. On 409 we
    // REBASE: fetch the winning manifest and replay ONLY our delta (base→current)
    // onto it via mergeManifest (folders + files merged per record, name preserved),
    // then retry — up to 5 times. This preserves a concurrent editor's files/folders
    // instead of overwriting them with our stale copy (the module-store data-loss
    // class). The `mutation` argument is now vestigial — the delta is derived from
    // the tracked base, so a caller that batched several edits keeps all of them.
    async _saveFolder(vaultId, _mutation) {
        const entry = this.sharedFolders.find((sf) => sf.vaultId === vaultId);
        const vkBytes = this._folderKeys && this._folderKeys[vaultId];
        if (! entry || ! vkBytes) throw new Error('Vault key not available for ' + vaultId);

        let ok = false;
        let conflicts = 0;
        while (! ok && conflicts < 5) {
            const tree = this.sharedTree[vaultId] || { folders: [], files: [] };
            const ours = { name: entry.name, folders: tree.folders || [], files: tree.files || [] };
            const sealed = await VaultShareCrypto.sealVaultManifest(ours, vkBytes);
            const body = JSON.stringify({ sealed_manifest: sealed, expected_version: this._folderVersion[vaultId] });
            const res = await fetch('/vaults/' + vaultId + '/store', { method: 'PUT', headers: jsonHeaders(), body });
            if (res.ok) {
                this._folderVersion[vaultId] = (await res.json()).version;
                this._folderBase[vaultId] = jsonClone(ours);
                ok = true;
            } else if (res.status === 429) {
                const retryAfter = parseInt(res.headers.get('Retry-After') || '5', 10);
                await new Promise((r) => setTimeout(r, (isNaN(retryAfter) || retryAfter <= 0 ? 5 : Math.min(retryAfter, 60)) * 1000));
            } else if (res.status === 409) {
                conflicts++;
                const data = await res.json();
                let serverManifest;
                try {
                    serverManifest = data.sealed_manifest
                        ? await VaultShareCrypto.openVaultManifest(data.sealed_manifest, vkBytes)
                        : { name: entry.name, folders: [], files: [] };
                } catch (decErr) {
                    // The server manifest no longer decrypts with our cached key → a
                    // manager rotated the vault key concurrently (member removal). Don't
                    // throw (the caller swallows it and the client wedges). Reload the
                    // vault with the fresh wrapped key + tree and surface a conflict so the
                    // user can redo the edit against the new key.
                    window.llToast?.(labels.saveConflict || '');
                    // Drop this vault's stale cached key/tree so the reload re-derives the
                    // fresh wrapped key (the #27 preserve-branch skips already-loaded vaults).
                    delete this.sharedTree[vaultId]; delete this._folderKeys[vaultId];
                    delete this._folderVersion[vaultId]; delete this._folderBase[vaultId];
                    this.sharedFolders = this.sharedFolders.filter((sf) => sf.vaultId !== vaultId);
                    await this._loadSharedFolders();
                    return;
                }
                const server = { name: serverManifest.name ?? entry.name, folders: serverManifest.folders || [], files: serverManifest.files || [] };
                const merged = mergeManifest(this._folderBase[vaultId] || server, ours, server);
                // Merge IN PLACE — splice the tree's existing folders/files arrays rather
                // than reassigning this.sharedTree with new arrays. An in-flight upload
                // batch captured references to these exact arrays (uploadItems' activeFiles/
                // activeFolders); replacing them would orphan every row pushed after this
                // rebase. (Mirrors the personal sharded-store in-place merge.)
                const t = this.sharedTree[vaultId] || (this.sharedTree[vaultId] = { folders: [], files: [] });
                (t.folders || (t.folders = [])).splice(0, t.folders.length, ...(merged.folders || []));
                (t.files || (t.files = [])).splice(0, t.files.length, ...(merged.files || []));
                entry.name = merged.name ?? entry.name;
                // Advance the rebase base to the SERVER state we merged onto, so a second
                // consecutive 409 derives our delta afresh and cannot resurrect a record a
                // concurrent writer deleted between retries.
                this._folderBase[vaultId] = jsonClone(server);
                this._folderVersion[vaultId] = data.version;
            } else {
                throw new Error('Save shared folder failed: ' + res.status);
            }
        }
        if (! ok) await this._loadSharedFolders();
    },

    // All descendant folder ids of the given folders (inclusive of the roots).
    // Uses the active context's folder list (personal or shared).
    _folderClosure(folderIds) {
        const kill = new Set(folderIds);
        for (let grew = true; grew;) {
            grew = false;
            for (const f of this._activeFolders()) {
                if (! kill.has(f.id) && f.parent && kill.has(f.parent)) { kill.add(f.id); grew = true; }
            }
        }
        return kill;
    },

    // Keep only the newest N versions of a file; reclaim the overflow blobs.
    _trimVersions(entry) {
        const keep = config.maxVersions || 10;
        if (! entry.versions || entry.versions.length <= keep) return;
        const evicted = entry.versions.slice(keep);
        entry.versions = entry.versions.slice(0, keep);
        // A concurrent same-version restore on two devices can merge into two version
        // entries pointing at the SAME blob id; the current record can also share a
        // blob with a version. Only free an evicted blob that NOTHING kept still
        // references, or the survivor's snapshot 404s.
        const stillReferenced = new Set([entry.blob, entry.textRef, entry.embRef, ...entry.versions.map((v) => v.blob)].filter(Boolean));
        this._freeBlobs(evicted.map((v) => v.blob).filter((b) => b && ! stillReferenced.has(b)));
    },

    usage: { used: 0, quota: 0 },
    versions: { open: false, row: null, list: [], loading: false },

    // Version history lives in the file's manifest row (versions[]) — no server
    // round-trip. Each entry keeps its own wrapped key so its blob decrypts.
    openVersions(row) {
        // Shared files: look in the shared tree if the row carries sharedVaultId.
        const files = row.sharedVaultId
            ? (this.sharedTree[row.sharedVaultId]?.files ?? [])
            : this.manifest.files;
        const f = files.find((x) => x.id === row.id) || row;
        this.versions = {
            open: true, row, loading: false,
            list: (f.versions ?? []).map((v) => ({ ...v, created_at: v.created })),
        };
    },
    // Download a snapshot: fetch its ciphertext blob and decrypt with the
    // version's own wrapped key. Shared files use the vault blob URL + VK_folder.
    async downloadVersion(v) {
        try {
            const parentRow = this.versions.row;
            let buf;
            if (parentRow?.sharedVaultId) {
                const vk = this._folderKeys[parentRow.sharedVaultId];
                if (! vk) throw new Error('folder key not available');
                const res = await fetch(`/vaults/${parentRow.sharedVaultId}/blobs/raw/${v.blob}`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (! res.ok) throw new Error('fetch failed');
                buf = await res.arrayBuffer();
                saveBlobAs(window.Vault.decryptFileWith(buf, v.encFileKey, vk), v.name, v.mime);
            } else {
                const res = await fetch(`${config.rawBase}/${v.blob}`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (! res.ok) throw new Error('fetch failed');
                saveBlobAs(window.Vault.decryptFile(await res.arrayBuffer(), v.encFileKey), v.name, v.mime);
            }
        } catch (e) { this.error = labels.downloadFailed; }
    },
    // Restore a version: snapshot the current blob as a new version, then point
    // the row at the restored blob + its wrapped key (kept decryptable), cap, save.
    async restoreVersion(v) {
        if (! await this.$store.confirm.ask(labels.restoreConfirm || '')) return;
        const parentRow = this.versions.row;
        const sharedVaultId = parentRow?.sharedVaultId ?? null;
        const files = sharedVaultId
            ? (this.sharedTree[sharedVaultId]?.files ?? [])
            : this.manifest.files;
        const row = files.find((f) => f.id === parentRow.id);
        if (! row) return;
        row.versions = row.versions ?? [];
        row.versions.unshift({ id: crypto.randomUUID(), blob: row.blob, encFileKey: row.encFileKey, size: row.size, mime: row.mime, name: row.name, created: new Date().toISOString() });
        row.blob = v.blob;
        row.size = v.size;
        if (v.mime) row.mime = v.mime;
        row.encFileKey = v.encFileKey;
        if (!sharedVaultId) this._invalidateText(row);
        this._spliceWhere(row.versions, (x) => x.id === v.id);
        this._trimVersions(row);
        this._logActivity(row, 'restored');
        if (sharedVaultId) {
            await this._saveFolder(sharedVaultId, { op: 'upsertFile', item: row });
        } else {
            this.persist();
        }
        this.versions.open = false;
    },

    /* ---- Per-file activity log (client-side, inside the sealed manifest). Records
       mutations (create/rename/move/version/restore/trash) so a file carries its
       own history; bounded so it can't grow the manifest without limit. --- */
    _logActivity(f, action, detail = null) {
        if (! f) return;
        f.activity = f.activity ?? [];
        const e = { a: action, at: new Date().toISOString() };
        if (detail) e.d = detail;
        f.activity.unshift(e);
        if (f.activity.length > 50) f.activity.length = 50;
    },
    // Mark a file as opened/accessed — drives the Recent / Quick-Access view.
    _touchOpened(id) {
        const f = this._activeFiles().find((x) => x.id === id);
        if (! f) return;
        f.openedAt = new Date().toISOString();
        if (this._isSharedContext()) {
            this._saveFolder(this.activeShared, { op: 'upsertFile', item: f }).catch(() => {});
        } else {
            this.persist();
        }
    },
    // Human-facing label + relative time for an activity entry (rendered in the
    // info panel). The label map lives in `labels` (from the blade).
    activityLabel(a) { return (labels.activity && labels.activity[a]) || a; },

    /* ---- Public share links for a file or a whole folder (zero-knowledge) ----
       Mirrors the gallery: a fresh share key (SK) is generated, each blob's
       per-file key is unwrapped with the vault key and re-wrapped under SK, and
       only the sealed manifest + ciphertext reach the server. SK lives in the
       link fragment and in our own sealed manifest (entry.share.sk) so the owner
       can re-copy the link; it never reaches the server. --- */
    share: { open: false, kind: '', ref: null, name: '', busy: false, password: '', expiresAt: '', link: '', error: '', hasPassword: false },
    openShare(row) {
        const src = row.kind === 'folder' ? this.manifest.folders.find((f) => f.id === row.id) : this.manifest.files.find((f) => f.id === row.id);
        const s = src?.share;
        this.share = {
            open: true, kind: row.kind, ref: row.id, name: row.name, busy: false, error: '',
            password: '', expiresAt: s?.expiresAt || '', hasPassword: ! ! s?.hasPassword,
            link: s?.token ? this._shareLink(s.token, s.sk) : '',
        };
    },
    closeShare() { this.share.open = false; this.share.ref = null; this.share.password = ''; },
    _shareLink(token, sk) { return `${config.shareBase}/${token}#s:${sk}`; },
    _shareSrc() { return this.share.kind === 'folder' ? this.manifest.folders.find((f) => f.id === this.share.ref) : this.manifest.files.find((f) => f.id === this.share.ref); },
    _relPath(f, rootId, byId) {
        const parts = []; let cur = f.folder;
        while (cur != null && cur !== rootId && byId.has(cur)) { parts.unshift(byId.get(cur).name); cur = byId.get(cur).parent; }
        return parts.join('/');
    },
    // Seal a share manifest: the file (or every non-trashed file under the folder),
    // each with its per-file key re-wrapped under the share key.
    async _buildShareManifest(sk) {
        const refs = [], entries = [];
        const wrap = async (f, path) => {
            if (! f.blob || ! f.encFileKey) return;
            const fk = window.Vault.unwrapContentKey(f.encFileKey);
            entries.push({ name: f.name, mime: f.mime || 'application/octet-stream', size: f.size || 0, path: path || '', ref: f.blob, key: await window.ShareCrypto.wrap(fk, sk) });
            refs.push(f.blob);
        };
        if (this.share.kind === 'file') {
            const f = this.manifest.files.find((x) => x.id === this.share.ref);
            if (f) await wrap(f, '');
        } else {
            const rootId = this.share.ref;
            const set = this.subtree(rootId);
            const byId = new Map(this.manifest.folders.map((x) => [x.id, x]));
            for (const f of this.manifest.files) if (! f.trashed && set.has(f.folder)) await wrap(f, this._relPath(f, rootId, byId));
        }
        const manifest = { kind: this.share.kind, name: this.share.name, files: entries };
        const sealed = await window.ShareCrypto.wrap(new TextEncoder().encode(JSON.stringify(manifest)), sk);
        return { sealed, refs: [...new Set(refs)] };
    },
    _shareBody(sealed, refs) {
        const body = { kind: this.share.kind, sealed_manifest: sealed, blob_refs: refs, allow_download: true };
        if (this.share.expiresAt) body.expires_at = new Date(this.share.expiresAt).toISOString();
        return body;
    },
    async createShare() {
        if (this.share.busy) return;
        this.share.busy = true; this.share.error = '';
        try {
            const sk = await window.ShareCrypto.newKey();
            const keys = await shareKeys(sk, this.share.password.trim());
            const { sealed, refs } = await this._buildShareManifest(keys.protectedKey || keys.sk);
            if (! refs.length) { this.share.error = labels.shareEmpty || 'empty'; this.share.busy = false; return; }
            const { token, version } = await postForm(config.fileSharesUrl, this._shareBody(sealLabel(sealed, keys), refs));
            const src = this._shareSrc();
            if (src) src.share = { token, ...keys, kind: this.share.kind, expiresAt: this.share.expiresAt || null, created: new Date().toISOString(), version: version ?? 0 };
            this.share.hasPassword = keys.hasPassword;
            this.share.password = '';
            this.share.link = this._shareLink(token, sk);
            this.persist();
        } catch (e) { this.share.error = labels.shareError || 'error'; } finally { this.share.busy = false; }
    },
    async updateShare() {
        const src = this._shareSrc();
        if (! src?.share || this.share.busy) return;
        this.share.busy = true; this.share.error = '';
        try {
            const keys = await shareKeys(src.share.sk, this.share.password.trim(), src.share);
            const { sealed, refs } = await this._buildShareManifest(keys.protectedKey || keys.sk);
            const body = this._shareBody(sealLabel(sealed, keys), refs);
            if (src.share.hasPassword && ! src.share.protectedKey) body.clear_password = true;
            // Optimistic concurrency: 409 (→ error) rather than clobber a concurrent
            // edit from another device. Older shares have no version → blind path.
            if (src.share.version != null) body.expected_version = src.share.version;
            const upd = await postForm(`${config.fileSharesUrl}/${src.share.token}`, body, 'PUT');
            if (upd && upd.version != null) src.share.version = upd.version;
            src.share.expiresAt = this.share.expiresAt || null;
            Object.assign(src.share, keys);
            this.share.hasPassword = keys.hasPassword;
            this.share.password = '';
            this.persist();
        } catch (e) { this.share.error = labels.shareError || 'error'; } finally { this.share.busy = false; }
    },
    async revokeShare() {
        const src = this._shareSrc();
        if (! src?.share) return;
        this.share.busy = true;
        try { await postForm(`${config.fileSharesUrl}/${src.share.token}`, null, 'DELETE'); } catch (e) { /* best effort */ }
        delete src.share; this.share.link = ''; this.share.busy = false;
        this.persist();
    },
    async copyShareLink() { if (! this.share.link) return; try { await navigator.clipboard.writeText(this.share.link); window.llToast(labels.shareCopied || ''); } catch (e) { /* clipboard blocked */ } },

    // Persist the whole workspace: schedule a debounced, sealed save of the files
    // opaque store (the file arrays are live references into it). LLFilesStore
    // coalesces rapid edits and handles optimistic-concurrency + retry itself.
    persist() {
        if (this.state === 'ready') window.LLFilesStore.touch();
        return Promise.resolve();
    },
    // Kept as thin aliases so existing call sites don't need to change:
    // LLFilesStore already debounces, and there is no stale whole-tree PUT to
    // cancel anymore (every save seals the current files state).
    _schedulePersist() { this.persist(); },
    _cancelPendingPersist() {},

    /* ---- Derived views ---- */

    get breadcrumb() {
        const chain = [];
        let cur = this.cwd;
        const byId = new Map(this._activeFolders().map((f) => [f.id, f]));
        while (cur != null && byId.has(cur)) {
            chain.unshift(byId.get(cur));
            cur = byId.get(cur).parent;
        }
        return chain;
    },

    get currentFolderName() {
        return this.breadcrumb.length ? this.breadcrumb[this.breadcrumb.length - 1].name : null;
    },

    get trashView() { return this.view === 'trash'; },
    // Count of items with a live public share link (for the sidebar badge).
    get sharedCount() { return this._activeFolders().filter((d) => d.share).length + this._activeFiles().filter((f) => f.share && ! f.trashed).length; },

    get trashCount() {
        return this._activeFiles().filter((f) => f.trashed).length;
    },

    get favCount() {
        return this._activeFiles().filter((f) => f.favorite && ! f.trashed).length;
    },

    // Lives only inside the ready template. Keep the sorted result local to
    // this view so locking destroys it and paging never sorts the tree again.
    filePages() {
        return {
            results: [],
            number: 1,
            pageSize: 50,
            perPageOptions: [25, 50, 100],
            get pageCount() { return Math.max(1, Math.ceil(this.results.length / this.pageSize)); },
            get page() { return Math.min(this.number, this.pageCount); },
            get visibleRows() {
                const start = (this.page - 1) * this.pageSize;
                return this.results.slice(start, start + this.pageSize);
            },
            setPageSize(size) { this.pageSize = size; this.gotoPage(1); },
            gotoPage(page) {
                this.number = Math.max(1, Math.min(this.pageCount, page));
                this.$el.closest('[data-files-browser]')?.scrollIntoView({ block: 'start' });
            },
        };
    },

    get rows() {
        const q = (this._q || '').trim(); // debounced + lowercased search term
        if (q) void this._contentReady; // re-filter as file content decrypts into the index
        const tag = this.activeTag;
        const factor = this.sortDir === 'desc' ? -1 : 1;
        const compare = new Intl.Collator(undefined, { sensitivity: 'base', numeric: true }).compare;
        const byName = (a, b) => compare(a.name, b.name);
        const base = this.sortKey === 'size' ? ((a, b) => (a.size || 0) - (b.size || 0))
            : this.sortKey === 'date' ? ((a, b) => new Date(a.created || 0) - new Date(b.created || 0))
                : byName;
        const cmp = (a, b) => factor * (base(a, b) || byName(a, b));
        // Match the filename OR the extracted file content (lazily decrypted into
        // the module-scoped fileText index; warmed in the background on load).
        const search = (list) => q === '' ? list : list.filter((x) => x.name.toLowerCase().includes(q) || (fileText[x.id] || '').includes(q));

        const activeFiles = this._activeFiles();
        const activeFolders = this._activeFolders();

        // Flat views (trash / favorites / recent): a tree-wide file list, not
        // folder-scoped.
        if (this.view === 'trash') {
            return search(activeFiles.filter((f) => f.trashed)).map((f) => ({ ...f, kind: 'file' })).sort(cmp);
        }
        if (this.view === 'favorites') {
            return search(activeFiles.filter((f) => f.favorite && ! f.trashed)).map((f) => ({ ...f, kind: 'file' })).sort(cmp);
        }
        if (this.view === 'recent') {
            // Quick-Access: most-recently opened first, falling back to upload time
            // for files never opened. Only files touched at some point surface high.
            return search(activeFiles.filter((f) => ! f.trashed))
                .map((f) => ({ ...f, kind: 'file' }))
                .sort((a, b) => new Date(b.openedAt || b.created || 0) - new Date(a.openedAt || a.created || 0)).slice(0, 100);
        }
        if (this.view === 'shared') {
            // Everything that currently has a public share link — folders first.
            const folders = activeFolders.filter((d) => d.share).map((d) => ({ ...d, kind: 'folder' }));
            const files = activeFiles.filter((f) => f.share && ! f.trashed).map((f) => ({ ...f, kind: 'file' }));
            return search([...folders, ...files]).sort(cmp);
        }

        // A text search or an active tag filter switches from folder browsing to
        // a flat, tree-wide result set.
        const inScope = (list) => {
            let scoped = (q === '' && tag === '')
                ? list.filter((x) => (x.parent ?? x.folder ?? null) === this.cwd)
                : list;
            // Match filename OR extracted content (folders have no content, so
            // fileText[id] is '' and they fall back to a name match).
            if (q !== '') scoped = scoped.filter((x) => x.name.toLowerCase().includes(q) || (fileText[x.id] || '').includes(q));
            if (tag !== '') scoped = scoped.filter((x) => (x.tags ?? []).includes(tag));
            return scoped;
        };

        const folders = inScope(activeFolders).map((f) => ({ ...f, kind: 'folder' }));
        // Hide trashed files (e.g. deleted over WebDAV): data() returns them with
        // a `trashed` timestamp so sync keeps their state, but they must not show.
        const files = inScope(activeFiles.filter((f) => ! f.trashed)).map((f) => ({ ...f, kind: 'file' }));

        const sorted = [...folders.sort(cmp), ...files.sort(cmp)];
        // At personal root (no search/tag), surface the user's shared folders as
        // folder rows with a people badge; clicking enters the shared context.
        if (this.activeShared === null && this.cwd === null && q === '' && tag === '') {
            const sharedRows = this.sharedFolders.map((f) => ({
                kind: 'folder', shared: true, vaultId: f.vaultId, id: f.vaultId, name: f.name, role: f.role,
            })).sort(cmp);
            return [...sharedRows, ...sorted];
        }
        return sorted;
    },

    // Every tag used anywhere in the manifest, for suggestions.
    get allTags() {
        const set = new Set();
        for (const x of [...this._activeFolders(), ...this._activeFiles()]) {
            for (const t of x.tags ?? []) set.add(t);
        }
        return [...set].sort((a, b) => a.localeCompare(b));
    },

    // Rich category (uses the filename extension + MIME) for a row.
    fileCat(row) {
        return fileCategory(row?.name, row?.mime);
    },

    typeLabel(file) {
        return labels.types?.[this.fileCat(file)] ?? file?.mime ?? '';
    },

    // Small type icon path for a file row.
    fileIconPath(row) {
        return CATEGORY_ICON[this.fileCat(row)] ?? CATEGORY_ICON.OTHER;
    },

    // iOS tinted-chip tint for a row (folder tint for folders, category tint for files).
    rowTint(row) { return row.kind === 'folder' ? FOLDER_TINT : categoryTint(row.name, row.mime || ''); },

    // Heroicon path for a row's chip glyph (folder glyph for folders, category glyph for files).
    rowIconPath(row) { return row.kind === 'folder' ? FOLDER_ICON_PATH : (CATEGORY_ICON[fileCategory(row.name, row.mime || '')] || CATEGORY_ICON.OTHER); },

    // Localized specific type label for a file row (via the Blade-passed map).
    rowLabel(row) {
        if (row.kind === 'folder') return labels.folderLabel || 'Folder';
        const tok = fileTypeLabel(row.name, row.mime || '').replace('filetype.', '');
        return (labels.filetypeLabels && labels.filetypeLabels[tok]) || (labels.filetypeLabels && labels.filetypeLabels.other) || '';
    },

    fmtSize: formatBytes,

    fmtDate: formatDate,

    /* ---- Information ---- */

    openInfo(row) {
        this.infoRow = row;
        this.infoNote = row.note || '';
        this.infoOpen = true;
    },

    // Save the note on the current info file. The note is plaintext inside the
    // sealed manifest — just edit the row and schedule a save.
    saveNote() {
        const row = this.infoRow;
        if (! row || row.kind !== 'file') return;
        if (! this._canEditActive()) return;
        const note = this.infoNote.trim();
        if ((row.note || '') === note) return;
        if (row.sharedVaultId) {
            const vaultId = row.sharedVaultId;
            const f = (this.sharedTree[vaultId]?.files ?? []).find((x) => x.id === row.id);
            if (f) { f.note = note; row.note = note; this._saveFolder(vaultId, { op: 'upsertFile', item: f }).catch(() => {}); }
        } else {
            const f = this.manifest.files.find((x) => x.id === row.id);
            if (f) f.note = note;
            row.note = note;
            this.persist();
        }
    },

    // Direct children of a folder (files + subfolders), counted client-side —
    // the count lives only in the decrypted manifest, never on the server.
    folderItemCount(row) {
        if (! row) return 0;
        const files = this._activeFiles().filter((f) => (f.folder ?? null) === row.id).length;
        const folders = this._activeFolders().filter((f) => (f.parent ?? null) === row.id).length;
        return files + folders;
    },

    /* ---- Migrate a Markdown file into a note ---- */

    isMarkdown(row) {
        if (! row || row.kind !== 'file') return false;
        return /\.(md|markdown)$/i.test(row.name || '') || (row.mime || '').includes('markdown');
    },

    openMigrate(row) {
        this.migrateRow = row;
        this.migrateDelete = true;
        this.migrateOpen = true;
    },

    // Create a note from a title + content. Notes live in the same opaque store,
    // so this just adds a row to the shared notes manifest (no plaintext ever
    // leaves the vault) and schedules a sealed save.
    async migrateAddNote(note) {
        try {
            // Notes graduated to the sharded LLNotesStore (spec §3b).
            const ns = window.LLNotesStore;
            while (! this.$store.vault.ready) { await new Promise((r) => setTimeout(r, 20)); }
            if (! this.$store.vault.unlocked) return false;
            if (! ns.loaded) await ns.load();
            const rec = {
                id: ns.newId(),
                title: note.title || '', content: note.content || '',
                tags: [], pinned: false, trashed: false, updated: new Date().toISOString(),
            };
            ns.data.notes.unshift(rec);
            // DURABLY persist the note before the caller deletes the source file +
            // frees its blobs. A fire-and-forget touch() would let a frozen (degraded)
            // notes store or a tab close within the debounce window silently drop the
            // note while the source is already gone — permanent document loss. Await the
            // flush and confirm it landed (mirrors convertSharedToPersonal).
            let ok = true;
            const prevOnError = ns._onError;
            ns._onError = () => { ok = false; };
            try { await ns.flush(); } finally { ns._onError = prevOnError; }
            if (! ok || ns.degraded) {
                // Roll the note back out so we don't leave a half-migrated ghost.
                const i = ns.data.notes.findIndex((n) => n.id === rec.id);
                if (i >= 0) ns.data.notes.splice(i, 1);
                return false;
            }
            return true;
        } catch (e) {
            return false;
        }
    },

    // Decrypt a Markdown file in the browser, create a note from it (title =
    // filename without extension), then optionally delete the source file.
    async applyMigrate() {
        const row = this.migrateRow;
        const del = this.migrateDelete;
        if (! row || this.migrateBusy) return;
        // Note: both files AND notes are zero-knowledge, so the content stays
        // encrypted end to end — no vault-exit warning needed here.
        this.migrateBusy = true;
        this.error = '';
        try {
            const plain = await this.fetchPlain(row);
            const text = new TextDecoder('utf-8').decode(plain);
            const ok = await this.migrateAddNote({
                title: (row.name || '').replace(/\.(md|markdown)$/i, ''),
                content: text,
            });
            if (! ok) {
                this.error = labels.migrateFailed;
                return;
            }

            if (del) {
                const src = this.manifest.files.find((x) => x.id === row.id);
                const blobs = src ? [src.blob, ...(src.textRef ? [src.textRef] : []), ...(src.embRef ? [src.embRef] : []), ...(src.versions ?? []).map((v) => v.blob)] : [];
                this._spliceWhere(this.manifest.files, (x) => x.id === row.id);
                this.persist();
                this._freeBlobs(blobs);
            }
            this.migrateOpen = false;
        } catch (e) {
            this.error = labels.migrateFailed;
        } finally {
            this.migrateBusy = false;
        }
    },

    // Human-readable path of the folder an item lives in ("All files / A / B").
    infoFolderPath(row) {
        const root = labels.rootFolder ?? '';
        if (! row) return root;
        const parentId = row.kind === 'folder' ? (row.parent ?? null) : (row.folder ?? null);
        if (parentId == null) return root;
        const byId = new Map(this._activeFolders().map((f) => [f.id, f]));
        const chain = [];
        let cur = parentId;
        while (cur != null && byId.has(cur)) {
            chain.unshift(byId.get(cur).name);
            cur = byId.get(cur).parent;
        }
        return [root, ...chain].join(' / ');
    },

    /* ---- New folder modal ---- */

    openNewFolder() {
        this.newFolderName = '';
        this.newFolderShared = false;
        this.newFolderModal = true;
        this.$nextTick(() => { this.$refs.newFolderInput?.focus(); });
    },

    async submitNewFolder() {
        const n = this.newFolderName.trim();
        if (! n) return;
        try {
            if (this.newFolderShared && ! this._isSharedContext()) {
                await this.createSharedFolder(n);
            } else {
                await this.mkdir(n);
            }
            // Close only on success so a failure keeps the entered name + surfaces the error.
            this.newFolderModal = false;
            this.newFolderName = '';
        } catch (e) {
            this.error = (e && e.message) ? e.message : String(e);
        }
    },

    /* ---- Structure operations ---- */

    async mkdir(name) {
        name = (name || '').trim();
        if (! name) return;
        if (! this._canEditActive()) return;
        const folder = { id: crypto.randomUUID(), name, parent: this.cwd };
        if (this._isSharedContext()) {
            const vaultId = this.activeShared;
            (this.sharedTree[vaultId]?.folders ?? []).push(folder);
            await this._saveFolder(vaultId, { op: 'upsertFolder', item: folder });
        } else {
            this.manifest.folders.push(folder);
            await this.persist().catch(() => this.load());
        }
    },

    startRename(row) {
        this.renaming = row.id;
        this.renameValue = row.name;
        this.$nextTick(() => this.$refs['rename']?.focus());
    },

    async applyRename(row) {
        const name = this.renameValue.trim();
        this.renaming = null;
        if (! name || name === row.name) return;
        if (! this._canEditActive()) return;
        if (this._isSharedContext()) {
            const vaultId = this.activeShared;
            const tree = this.sharedTree[vaultId];
            const list = row.kind === 'folder' ? (tree?.folders ?? []) : (tree?.files ?? []);
            const item = list.find((x) => x.id === row.id);
            if (item) {
                if (row.kind !== 'folder') this._logActivity(item, 'renamed', name);
                item.name = name;
                const op = row.kind === 'folder' ? 'upsertFolder' : 'upsertFile';
                await this._saveFolder(vaultId, { op, item });
            }
        } else {
            const list = row.kind === 'folder' ? this.manifest.folders : this.manifest.files;
            const item = list.find((x) => x.id === row.id);
            if (item) {
                if (row.kind !== 'folder') this._logActivity(item, 'renamed', name);
                item.name = name;
                await this.persist().catch(() => this.load());
            }
        }
    },

    /* ---- Selection ---- */

    rowKey: (row) => `${row.kind}:${row.id}`,

    togglePage(event, rows) {
        const keys = new Set(this.selected);
        for (const row of rows) {
            if (event.target.checked) keys.add(this.rowKey(row));
            else keys.delete(this.rowKey(row));
        }
        this.selected = [...keys];
    },

    get selectionRefs() {
        if (!this.selected.length) return [];
        const wanted = new Set(this.selected);
        const found = new Map();
        for (const [kind, items] of [['folder', this._activeFolders()], ['file', this._activeFiles()]]) {
            for (const item of items) {
                const key = kind + ':' + item.id;
                if (wanted.has(key)) found.set(key, item);
                if (found.size === wanted.size) break;
            }
            if (found.size === wanted.size) break;
        }
        return this.selected.map((key) => {
            const [kind, id] = key.split(':');
            const item = found.get(key);
            return item ? { kind, id, name: item.name } : null;
        }).filter(Boolean);
    },

    // Expand a folder id to its whole subtree of folder ids.
    // Uses the active context's folder list (personal or shared).
    subtree(id) {
        const set = new Set([id]);
        let grew = true;
        while (grew) {
            grew = false;
            for (const f of this._activeFolders()) {
                if (f.parent != null && set.has(f.parent) && ! set.has(f.id)) {
                    set.add(f.id);
                    grew = true;
                }
            }
        }
        return set;
    },

    openMove(row) {
        this.moveRefs = row ? [{ kind: row.kind, id: row.id }] : this.selectionRefs;
        this.moveTarget = '';
        this.moveOpen = this.moveRefs.length > 0;
    },

    // Folders eligible as a move target (never a selected folder's own subtree).
    get moveOptions() {
        const excluded = new Set();
        for (const ref of this.moveRefs) {
            if (ref.kind === 'folder') {
                for (const id of this.subtree(ref.id)) excluded.add(id);
            }
        }
        const folders = this._activeFolders();
        const byId = new Map(folders.map((x) => [x.id, x]));
        const path = (f) => {
            const parts = [f.name];
            let cur = f.parent;
            while (cur != null && byId.has(cur)) { parts.unshift(byId.get(cur).name); cur = byId.get(cur).parent; }
            return parts.join(' / ');
        };
        return folders
            .filter((f) => ! excluded.has(f.id))
            .map((f) => ({ id: f.id, label: path(f) }))
            .sort((a, b) => a.label.localeCompare(b.label));
    },

    async applyMove() {
        const refs = this.moveRefs;
        this.moveOpen = false;
        this.moveRefs = [];
        if (! refs.length) return;
        if (! this._canEditActive()) return;
        const target = this.moveTarget === '' ? null : this.moveTarget;
        if (this._isSharedContext()) {
            const vaultId = this.activeShared;
            const tree = this.sharedTree[vaultId];
            const movedItems = [];
            for (const ref of refs) {
                if (ref.kind === 'folder') {
                    if (target !== null && this.subtree(ref.id).has(target)) continue;
                    const f = (tree?.folders ?? []).find((x) => x.id === ref.id);
                    if (f) { f.parent = target; movedItems.push({ op: 'upsertFolder', item: f }); }
                } else {
                    const f = (tree?.files ?? []).find((x) => x.id === ref.id);
                    if (f) { f.folder = target; this._logActivity(f, 'moved'); movedItems.push({ op: 'upsertFile', item: f }); }
                }
            }
            this.selected = [];
            // Save once with the last mutation; the full tree is always re-sealed.
            if (movedItems.length) {
                await this._saveFolder(vaultId, movedItems[movedItems.length - 1]);
            }
        } else {
            for (const ref of refs) {
                if (ref.kind === 'folder') {
                    if (target !== null && this.subtree(ref.id).has(target)) continue; // never into own subtree
                    const f = this.manifest.folders.find((x) => x.id === ref.id);
                    if (f) f.parent = target;
                } else {
                    const f = this.manifest.files.find((x) => x.id === ref.id);
                    if (f) { f.folder = target; this._logActivity(f, 'moved'); }
                }
            }
            this.selected = [];
            // If the move fails to save, re-sync from the server so the client never
            // shows items in a folder they were not actually moved to (a later delete
            // of the old folder would then look like data loss).
            await this.persist().catch(() => this.load());
        }
    },

    /* ---- Drag & drop into folders ---- */

    // Parent folder of the current directory (null = root), for the ".." row.
    get parentFolderId() {
        const f = this._activeFolders().find((x) => x.id === this.cwd);
        return f ? (f.parent ?? null) : null;
    },

    onDragStart(event, row) {
        this.dragItem = { kind: row.kind, id: row.id };
        event.dataTransfer.effectAllowed = 'move';
        try { event.dataTransfer.setData('text/plain', row.id); } catch (e) { /* ignore */ }
    },

    onDragEnd() {
        this.dragItem = null;
    },

    // Move the dragged item into a folder (null = root / parent via "..").
    async dropInto(targetFolderId) {
        const item = this.dragItem;
        this.dragItem = null;
        if (! item) return;
        if (! this._canEditActive()) return;
        if (this._isSharedContext()) {
            const vaultId = this.activeShared;
            const tree = this.sharedTree[vaultId];
            if (item.kind === 'folder') {
                if (item.id === targetFolderId) return;
                if (targetFolderId !== null && this.subtree(item.id).has(targetFolderId)) return;
                const f = (tree?.folders ?? []).find((x) => x.id === item.id);
                if (f && (f.parent ?? null) !== targetFolderId) { f.parent = targetFolderId; await this._saveFolder(vaultId, { op: 'upsertFolder', item: f }); }
            } else {
                const f = (tree?.files ?? []).find((x) => x.id === item.id);
                if (f && (f.folder ?? null) !== targetFolderId) { f.folder = targetFolderId; await this._saveFolder(vaultId, { op: 'upsertFile', item: f }); }
            }
        } else {
            if (item.kind === 'folder') {
                if (item.id === targetFolderId) return;
                if (targetFolderId !== null && this.subtree(item.id).has(targetFolderId)) return; // no cycle
                const f = this.manifest.folders.find((x) => x.id === item.id);
                if (f && (f.parent ?? null) !== targetFolderId) { f.parent = targetFolderId; await this.persist().catch(() => this.load()); }
            } else {
                const f = this.manifest.files.find((x) => x.id === item.id);
                if (f && (f.folder ?? null) !== targetFolderId) { f.folder = targetFolderId; await this.persist().catch(() => this.load()); }
            }
        }
    },

    openTags(row) {
        this.tagsRef = { kind: row.kind, id: row.id };
        this.tagsValue = (row.tags ?? []).join(', ');
        this.tagsOpen = true;
    },

    async applyTags() {
        const ref = this.tagsRef;
        this.tagsOpen = false;
        this.tagsRef = null;
        if (! ref) return;
        if (! this._canEditActive()) return;
        const tags = [...new Set(this.tagsValue.split(',').map((t) => t.trim()).filter(Boolean))];
        if (this._isSharedContext()) {
            const vaultId = this.activeShared;
            const tree = this.sharedTree[vaultId];
            const list = ref.kind === 'folder' ? (tree?.folders ?? []) : (tree?.files ?? []);
            const item = list.find((x) => x.id === ref.id);
            if (item) {
                item.tags = tags;
                const op = ref.kind === 'folder' ? 'upsertFolder' : 'upsertFile';
                await this._saveFolder(vaultId, { op, item });
            }
        } else {
            const list = ref.kind === 'folder' ? this.manifest.folders : this.manifest.files;
            const item = list.find((x) => x.id === ref.id);
            if (item) {
                item.tags = tags;
                await this.persist().catch(() => this.load());
            }
        }
    },

    confirmDelete(row) {
        this.deleteRefs = row ? [{ kind: row.kind, id: row.id, name: row.name }] : this.selectionRefs;
        this.deleteOpen = this.deleteRefs.length > 0;
    },

    // Delete via the modal: to the trash (soft) or permanently. A folder brings
    // its whole subtree. Everything is a manifest edit — trash is just a flag;
    // permanent removal also reclaims the content blobs (file + versions).
    async applyDelete(permanent = false) {
        const refs = this.deleteRefs;
        this.deleteOpen = false;
        this.deleteRefs = [];
        if (! refs.length) return;
        if (! this._canEditActive()) return;
        const fileIds = new Set(refs.filter((r) => r.kind === 'file').map((r) => r.id));
        const folderIds = refs.filter((r) => r.kind === 'folder').map((r) => r.id);
        const killFolders = this._folderClosure(folderIds);

        if (this._isSharedContext()) {
            const vaultId = this.activeShared;
            const tree = this.sharedTree[vaultId];
            const activeFiles = tree?.files ?? [];
            const activeFolders = tree?.folders ?? [];
            // Directly-selected files + every file inside a deleted folder subtree.
            const targets = activeFiles.filter((f) => fileIds.has(f.id) || killFolders.has(f.folder));

            if (permanent) {
                const blobs = [];
                for (const f of targets) { blobs.push(f.blob); if (f.textRef) blobs.push(f.textRef); if (f.embRef) blobs.push(f.embRef); for (const v of f.versions ?? []) blobs.push(v.blob); }
                const kill = new Set(targets.map((f) => f.id));
                this._spliceWhere(activeFiles, (f) => kill.has(f.id));
                this._spliceWhere(activeFolders, (f) => killFolders.has(f.id));
                // Fix 1: pass the real deleted ids so 409 re-apply removes exactly the right entries.
                const deletedFileIds = [...kill];
                const deletedFolderIds = [...killFolders];
                // AWAIT the durable save first: its 409 rebase pulls the server tree and
                // merges in any files another editor uploaded that our local tree does not
                // yet know about. Only reconcile AFTER that — a reconcile built from the
                // pre-merge (stale) tree would omit those files' blobs and prune them.
                let saveOk = true;
                try { await this._saveFolder(vaultId, { op: 'deleteFiles', ids: deletedFileIds, folderIds: deletedFolderIds }); }
                catch (_) { saveOk = false; }
                this._sharedFreeBlobs(vaultId, blobs);
                if (saveOk) this._sharedReconcileNow(vaultId).catch(() => {});
            } else {
                const stamp = new Date().toISOString();
                for (const f of targets) {
                    if (! f.trashed) { f.trashed = stamp; this._logActivity(f, 'trashed'); }
                    if (killFolders.has(f.folder)) f.folder = null;
                }
                this._spliceWhere(activeFolders, (f) => killFolders.has(f.id));
                // Use the last trashed file as the mutation marker (full tree is re-sealed).
                const lastTarget = targets[targets.length - 1];
                this._saveFolder(vaultId, lastTarget
                    ? { op: 'upsertFile', item: lastTarget }
                    : { op: 'deleteFolder', item: { id: [...killFolders][0] } })
                    .catch(() => {});
            }
        } else {
            // Directly-selected files + every file inside a deleted folder subtree.
            const targets = this.manifest.files.filter((f) => fileIds.has(f.id) || killFolders.has(f.folder));

            if (permanent) {
                const blobs = [];
                for (const f of targets) { blobs.push(f.blob); if (f.textRef) blobs.push(f.textRef); if (f.embRef) blobs.push(f.embRef); for (const v of f.versions ?? []) blobs.push(v.blob); }
                const kill = new Set(targets.map((f) => f.id));
                this._spliceWhere(this.manifest.files, (f) => kill.has(f.id));
                this._spliceWhere(this.manifest.folders, (f) => killFolders.has(f.id));
                this.persist();
                this._freeBlobs(blobs);
            } else {
                const stamp = new Date().toISOString();
                for (const f of targets) {
                    if (! f.trashed) { f.trashed = stamp; this._logActivity(f, 'trashed'); }
                    // The folder is gone from the tree, so detach to root — a restore
                    // then lands the file at the top level instead of nowhere.
                    if (killFolders.has(f.folder)) f.folder = null;
                }
                this._spliceWhere(this.manifest.folders, (f) => killFolders.has(f.id));
                this.persist();
            }
        }
        this.selected = [];
    },

    // Move an item straight to the trash (used by drag-and-drop onto the trash).
    trashItem(ref) {
        if (! this._canEditActive()) return;
        if (this._isSharedContext()) {
            const vaultId = this.activeShared;
            const tree = this.sharedTree[vaultId];
            let lastItem = null;
            let lastOp = 'upsertFile';
            if (ref.kind === 'folder') {
                const killFolders = this._folderClosure([ref.id]);
                const stamp = new Date().toISOString();
                for (const f of (tree?.files ?? [])) {
                    if (killFolders.has(f.folder)) { if (! f.trashed) f.trashed = stamp; f.folder = null; lastItem = f; }
                }
                this._spliceWhere(tree?.folders ?? [], (f) => killFolders.has(f.id));
                lastOp = lastItem ? 'upsertFile' : 'deleteFolder';
                if (! lastItem) lastItem = { id: ref.id };
            } else {
                const f = (tree?.files ?? []).find((x) => x.id === ref.id);
                if (f && ! f.trashed) { f.trashed = new Date().toISOString(); this._logActivity(f, 'trashed'); lastItem = f; }
            }
            this.selected = [];
            if (lastItem) this._saveFolder(vaultId, { op: lastOp, item: lastItem }).catch(() => {});
        } else {
            if (ref.kind === 'folder') {
                const killFolders = this._folderClosure([ref.id]);
                const stamp = new Date().toISOString();
                for (const f of this.manifest.files) {
                    if (killFolders.has(f.folder)) { if (! f.trashed) f.trashed = stamp; f.folder = null; }
                }
                this._spliceWhere(this.manifest.folders, (f) => killFolders.has(f.id));
            } else {
                const f = this.manifest.files.find((x) => x.id === ref.id);
                if (f && ! f.trashed) { f.trashed = new Date().toISOString(); this._logActivity(f, 'trashed'); }
            }
            this.selected = [];
            this.persist();
        }
    },

    // Restore a trashed file back into the browser (clear its flag).
    restore(row) {
        if (! this._canEditActive()) return;
        if (row.sharedVaultId) {
            const vaultId = row.sharedVaultId;
            const f = (this.sharedTree[vaultId]?.files ?? []).find((x) => x.id === row.id);
            if (! f) return;
            f.trashed = null;
            this._logActivity(f, 'untrashed');
            this._saveFolder(vaultId, { op: 'upsertFile', item: f }).catch(() => {});
        } else {
            const f = this.manifest.files.find((x) => x.id === row.id);
            if (! f) return;
            f.trashed = null;
            this._logActivity(f, 'untrashed');
            this.persist();
        }
    },

    // Permanently delete one trashed file + reclaim its blobs.
    async purge(row) {
        if (! await this.$store.confirm.ask(labels.purgeConfirm || '')) return;
        if (! this._canEditActive()) return;
        if (row.sharedVaultId) {
            const vaultId = row.sharedVaultId;
            const f = (this.sharedTree[vaultId]?.files ?? []).find((x) => x.id === row.id);
            if (! f) return;
            const blobs = [f.blob, ...(f.textRef ? [f.textRef] : []), ...(f.embRef ? [f.embRef] : []), ...(f.versions ?? []).map((v) => v.blob)];
            this._spliceWhere(this.sharedTree[vaultId].files, (x) => x.id === row.id);
            await this._saveFolder(vaultId, { op: 'deleteFile', item: { id: row.id } });
            this._sharedFreeBlobs(vaultId, blobs);
            this._sharedReconcileNow(vaultId).catch(() => {});
        } else {
            const f = this.manifest.files.find((x) => x.id === row.id);
            if (! f) return;
            const blobs = [f.blob, ...(f.textRef ? [f.textRef] : []), ...(f.embRef ? [f.embRef] : []), ...(f.versions ?? []).map((v) => v.blob)];
            this._spliceWhere(this.manifest.files, (x) => x.id === row.id);
            this.persist();
            this._freeBlobs(blobs);
        }
    },

    // Permanently delete every trashed file + reclaim their blobs.
    async emptyTrash() {
        if (! this.trashCount) return;
        if (! await this.$store.confirm.ask(labels.emptyTrashConfirm || '')) return;
        if (! this._canEditActive()) return;
        if (this._isSharedContext()) {
            const vaultId = this.activeShared;
            const tree = this.sharedTree[vaultId];
            const trashed = (tree?.files ?? []).filter((f) => f.trashed);
            const blobs = [];
            for (const f of trashed) { blobs.push(f.blob); if (f.textRef) blobs.push(f.textRef); if (f.embRef) blobs.push(f.embRef); for (const v of f.versions ?? []) blobs.push(v.blob); }
            // Fix 1: collect real ids before splicing so 409 re-apply removes exactly these entries.
            const trashedIds = trashed.map((f) => f.id);
            this._spliceWhere(tree?.files ?? [], (f) => f.trashed);
            await this._saveFolder(vaultId, { op: 'deleteFiles', ids: trashedIds });
            this._sharedFreeBlobs(vaultId, blobs);
            this._sharedReconcileNow(vaultId).catch(() => {});
        } else {
            const trashed = this.manifest.files.filter((f) => f.trashed);
            const blobs = [];
            for (const f of trashed) { blobs.push(f.blob); if (f.textRef) blobs.push(f.textRef); if (f.embRef) blobs.push(f.embRef); for (const v of f.versions ?? []) blobs.push(v.blob); }
            this._spliceWhere(this.manifest.files, (f) => f.trashed);
            this.persist();
            this._freeBlobs(blobs);
        }
    },

    // Toggle a file's favourite (a plain manifest flag).
    toggleFavorite(row) {
        if (! this._canEditActive()) return;
        if (row.sharedVaultId) {
            const vaultId = row.sharedVaultId;
            const f = (this.sharedTree[vaultId]?.files ?? []).find((x) => x.id === row.id);
            if (! f) return;
            f.favorite = ! f.favorite;
            if (row) row.favorite = f.favorite;
            this._saveFolder(vaultId, { op: 'upsertFile', item: f }).catch(() => {});
        } else {
            const f = this.manifest.files.find((x) => x.id === row.id);
            if (! f) return;
            f.favorite = ! f.favorite;
            if (row) row.favorite = f.favorite;
            this.persist();
        }
    },

    /* ---- Content operations ---- */

    upload(fileList) {
        return this.uploadItems([...fileList].map((f) => ({ file: f, path: f.name })));
    },

    // Upload files (optionally with relative paths from a dropped folder),
    // recreating the folder chain in the manifest under the current folder.
    // Existing sibling folders are reused by name so re-drops don't duplicate.
    // OS/editor junk that should never be uploaded — macOS, iOS, Windows, Linux
    // and Android metadata, thumbnail, lock and temp files.
    isJunkUpload(name) {
        const path = name || '';
        const n = path.split('/').pop();
        // Anything inside a junk/system directory of a dropped folder.
        if (/(^|\/)(__MACOSX|\.Spotlight-V100|\.Trashes|\.fseventsd|\.TemporaryItems|\.DocumentRevisions-V100|\$RECYCLE\.BIN|System Volume Information|\.thumbnails|LOST\.DIR|\.git)(\/|$)/i.test(path)) return true;
        return (
            // macOS / iOS
            /^\.DS_Store$/i.test(n) || /^\._/.test(n) || /^\.localized$/i.test(n)
            || /^\.AppleDouble$/i.test(n) || /^\.AppleDB$/i.test(n) || /^\.AppleDesktop$/i.test(n)
            || /^\.apdisk$/i.test(n) || /^Icon\r?$/.test(n)
            // Windows
            || /^Thumbs\.db$/i.test(n) || /^ehthumbs\.db$/i.test(n) || /^ehthumbs_vista\.db$/i.test(n)
            || /^desktop\.ini$/i.test(n) || /^\$RECYCLE\.BIN$/i.test(n) || /^~\$/.test(n) || /\.stackdump$/i.test(n)
            // Linux
            || /^\.directory$/i.test(n) || /^\.Trash-/i.test(n) || /^\.nfs[0-9a-f]+$/i.test(n)
            || /^\.fuse_hidden/i.test(n) || /^\.~lock\./i.test(n)
            // Android
            || /^\.nomedia$/i.test(n) || /^\.pending-/i.test(n) || /^\.trashed-/i.test(n)
            // Generic editor/browser temp + partial downloads
            || /\.(tmp|temp|swp|swo|swn|crdownload|part|partial|bak|old)$/i.test(n)
            || /~$/.test(n) || /^\.#/.test(n)
        );
    },

    async uploadItems(items) {
        // Drop OS/editor junk (e.g. .DS_Store, ._*, Thumbs.db) silently.
        items = (items || []).filter((it) => ! this.isJunkUpload(it.path || it.file?.name));
        if (! items.length) return;
        // Role guard: viewers cannot upload.
        if (! this._canEditActive() || this.state !== 'ready' || window.LLFilesStore.degraded) return;
        const session = fileText, destination = this.cwd;
        // A fresh batch when nothing is in flight clears the finished tray.
        if (this.uploadBatches === 0) this.uploads = [];
        this.uploadBatches++;

        // Shared-context: capture vaultId + key at batch start so they are stable
        // for the whole upload even if activeShared changes mid-batch.
        const sharedVaultId = this.activeShared;
        const sharedVk = sharedVaultId ? this._folderKeys[sharedVaultId] : null;

        // Target tree (folders list) for the dirCache / folderFor lookup.
        const activeFolders = sharedVaultId
            ? (this.sharedTree[sharedVaultId]?.folders ?? [])
            : this.manifest.folders;
        const activeFiles = sharedVaultId
            ? (this.sharedTree[sharedVaultId]?.files ?? [])
            : this.manifest.files;

        const dirCache = new Map(); // relative dir path -> folder id
        dirCache.set('', destination);
        const folderFor = (path) => {
            const parts = path.split('/');
            parts.pop(); // drop the filename
            let acc = '';
            let parent = destination;
            for (const seg of parts) {
                acc = acc ? `${acc}/${seg}` : seg;
                if (dirCache.has(acc)) {
                    parent = dirCache.get(acc);
                    continue;
                }
                const existing = activeFolders.find((f) => (f.parent ?? null) === parent && f.name === seg);
                const id = existing ? existing.id : crypto.randomUUID();
                if (! existing) {
                    activeFolders.push({ id, name: seg, parent });
                }
                dirCache.set(acc, id);
                parent = id;
            }
            return parent;
        };

        // Upload URL: shared folders use their own blob endpoint.
        const uploadUrl = sharedVaultId
            ? `/vaults/${sharedVaultId}/blobs/upload`
            : config.uploadUrl;

        // Show the whole batch immediately, then upload a few at a time. Concurrent
        // in-flight XHRs keep transferring even when the tab is backgrounded/frozen
        // (the browser freezes JS, not requests already in flight), whereas a
        // sequential loop would stall between files until the tab is focused again.
        const batch = this.uploads, start = batch.length;
        const active = () => fileText === session && this.state === 'ready' && !window.LLFilesStore.degraded
            && (!sharedVaultId || (sharedVk && this._folderKeys[sharedVaultId] === sharedVk))
            && (!destination || activeFolders.some(f => f.id === destination));
        for (const item of items) batch.push(item.file
            ? { name: item.file.name, state: 'pending', progress: 0, error: '' }
            : { name: item.path, state: 'error', progress: 0, error: labels.uploadUnreadable || labels.uploadFailed });

        const finished = () => {
            if (fileText !== session) return;
            this.uploadBatches--;
            this.refreshUsage();
            if (this.uploadBatches === 0 && batch.every(u => u.state === 'done')) {
                setTimeout(() => { if (this.uploads === batch && !this.uploading && batch.every(u => u.state === 'done')) this.dismissUploads(); }, 4000);
            }
        };
        const transfer = async (item, entry) => {
            let uploaded = false;
            try {
                if (!active()) throw new Error('Upload interrupted');
                // Zero-knowledge: encrypt in the browser, upload only ciphertext.
                // Large files stream — encrypted + uploaded part-by-part so neither
                // the whole file nor the whole ciphertext is ever held in memory
                // (constant-memory upload of any size). Small files take the simple
                // whole-in-memory path.
                let id, encFileKey;
                if (config.multipart && needsMultipart(item.file.size)) {
                    ({ id, encFileKey } = await uploadEncryptedParts(item.file, entry, uploadUrl, config.token, sharedVk, active));
                } else {
                    // Shared path: encrypt under VK_folder via encryptContentWith.
                    // Personal path: encrypt under the personal VK via encryptFile.
                    let enc;
                    if (sharedVk) {
                        const bytes = new Uint8Array(await item.file.arrayBuffer());
                        enc = window.Vault.encryptContentWith(bytes, { name: item.file.name, mime: item.file.type || 'application/octet-stream' }, sharedVk);
                    } else {
                        enc = await window.Vault.encryptFile(item.file);
                    }
                    // Neutral filename — the real name is sealed inside encMeta and
                    // never sent to the server. Padmé-pad the ciphertext so the
                    // stored blob size (recorded in file_blobs.size, and thus in the
                    // DB dump) is length-hidden and can't fingerprint the plaintext —
                    // the same treatment the gallery blob path already applies. The
                    // trailing pad sits after the self-delimiting secretstream frames,
                    // so decryption ignores it (no download-side stripping needed).
                    const cipher = new File([await padBlob(enc.blob)], 'blob.enc', { type: 'application/octet-stream' });
                    if (!active()) throw new Error('locked');
                    id = await this._uploadOne(cipher, entry, uploadUrl);
                    encFileKey = enc.encFileKey;
                }
                if (!active() || !id || !encFileKey) throw new Error('Upload interrupted');
                uploaded = true;
                const row = {
                    id: crypto.randomUUID(),
                    blob: id,
                    encFileKey,
                    name: item.file.name,
                    mime: item.file.type || 'application/octet-stream',
                    size: item.file.size,
                    folder: folderFor(item.path),
                    created: new Date().toISOString(),
                    versions: [],
                };
                if (sharedVaultId) {
                    // Shared upload: store in the shared tree and persist via _saveFolder.
                    // Tag the row with sharedVaultId so download/open can find the key.
                    row.sharedVaultId = sharedVaultId;
                    activeFiles.push(row);
                    this._logActivity(row, 'created');
                    await this._saveFolder(sharedVaultId, { op: 'upsertFile', item: row });
                } else {
                    // Personal upload: store in the personal manifest.
                    this.manifest.files.push(row);
                    this._logActivity(row, 'created');
                    // Auto-index text/PDF in the background. Images need OCR (slow)
                    // and most uploads aren't documents, so those index only via
                    // the explicit "Index contents" backfill.
                    if (row.size <= AUTO_INDEX_LIMIT && this._textCapable(row) && !/^image\//.test(row.mime)
                        && !/\.(jpe?g|png|gif|webp|bmp|tiff?|avif)$/i.test(row.name)) {
                        this._queueExtract(this.manifest.files.at(-1), item.file);
                    }
                    // Persist incrementally (debounced) so an interrupted bulk
                    // upload doesn't strand every uploaded blob without a row —
                    // the manifest is saved every ~2s instead of only at the end.
                    this._schedulePersist();
                }
                entry.state = 'done';
                entry.progress = 100;
            } catch (e) {
                entry.state = 'error';
                entry.error = e?.quota ? (labels.quotaExceeded || labels.uploadFailed)
                    : (e?.unreadable ? (labels.uploadUnreadable || labels.uploadFailed) : labels.uploadFailed);
                // Only retain a local file handle while this failure is visible.
                // A failed manifest update must not append the same row twice.
                if (!uploaded && active()) entry.retry = async () => {
                    if (entry.state !== 'error' || !active() || batch !== this.uploads) return;
                    Object.assign(entry, { state: 'pending', progress: 0, error: '', retry: null });
                    this.uploadBatches++;
                    try { await schedule(item, entry); } finally { finished(); }
                };
            }
        };
        const schedule = (item, entry) => {
            const send = () => uploadLane(() => transfer(item, entry));
            return needsMultipart(item.file.size) ? largeUploadLane(send) : send();
        };
        let next = 0;
        const worker = async () => {
            while (next < items.length && session === fileText) {
                const idx = next++;
                if (items[idx].file) await schedule(items[idx], batch[start + idx]);
            }
        };
        try {
            await Promise.all(Array.from({ length: Math.min(adaptiveConcurrency(), items.length) }, worker));
        } finally { finished(); }
    },

    // ---- Content search: client-side text extraction (zero-knowledge) ----
    // Which files can yield searchable text (plain-text family + PDF).
    _textCapable(f) {
        const ext = ((f.name || '').split('.').pop() || '').toLowerCase();
        return /^text\//.test(f.mime || '') || f.mime === 'application/pdf' || /^image\//.test(f.mime || '')
            || ['txt', 'md', 'markdown', 'csv', 'tsv', 'log', 'json', 'xml', 'yaml', 'yml', 'ini', 'conf', 'html', 'htm', 'js', 'ts', 'jsx', 'tsx', 'css', 'scss', 'py', 'sh', 'bash', 'c', 'h', 'cpp', 'hpp', 'cs', 'java', 'go', 'rs', 'php', 'rb', 'sql', 'pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff', 'avif'].includes(ext);
    },
    // Document text extraction (PDF text layer → OCR fallback; image → OCR; else decode)
    // lives in shared/doc-text.js and is shared with the finance receipts. ZK-safe (all
    // in the browser; pdf.js/tesseract lazy-loaded).
    _extractText(bytes, mime, name) { return extractDocText(bytes, mime, name); },
    // Store extracted text as its own sealed blob (keeps the manifest small).
    async _storeText(text) {
        const bytes = new TextEncoder().encode(text.slice(0, 2_000_000));
        const enc = await window.Vault.encryptFile(new File([bytes], 'text.txt', { type: 'text/plain' }));
        const cipher = new File([await padBlob(enc.blob)], 'blob.enc', { type: 'application/octet-stream' });
        const id = await this._uploadOne(cipher, {});
        if (! id || ! enc.encFileKey) throw new Error('Missing sealed index reference');
        return { ref: id, key: enc.encFileKey };
    },
    _invalidateText(f) {
        delete fileText[f.id];
        delete f.textKey;
        delete f.textRef;
        delete f.textSkip;
        delete f.textPending;
        this._contentReady++;
        if (f.size <= AUTO_INDEX_LIMIT && this._textCapable(f) && !/^image\//.test(f.mime)) this._queueExtract(f);
    },
    async _extractInto(f, source) {
        const index = fileText, blob = f.blob;
        const isCurrent = () => index === fileText && this.state === 'ready' && ! f.trashed && f.blob === blob;
        if (!isCurrent()) throw new Error('File changed');
        // A newly uploaded File is immutable. Reuse it instead of downloading
        // and decrypting the same document again. No handle survives reload.
        const buf = source ? await source.arrayBuffer() : await fetchDecrypt(config.rawBase, blob, f.encFileKey);
        if (! isCurrent()) throw new Error('File changed');
        const text = await this._extractText(new Uint8Array(buf), f.mime, f.name);
        if (! isCurrent() || typeof text !== 'string') throw new Error('Indexing interrupted');
        if (! text.trim()) {
            if (! f.textRef) f.textSkip = true;
            return false;
        }
        // Keep a previous index until its replacement has been sealed and stored.
        const stored = await this._storeText(text);
        if (! isCurrent()) throw new Error('File changed');
        f.textRef = stored.ref;
        f.textKey = stored.key;
        f.textSkip = false;
        index[f.id] = text.slice(0, 2_000_000).toLowerCase();
        return true;
    },
    unextractedCount() {
        return (this.manifest.files || []).filter((f) => ! f.trashed && ! f.textRef && ! f.textSkip && this._textCapable(f)).length;
    },
    // Index / OCR ONE file on demand (e.g. "scan this PDF"). Forces a redo even if
    // it was skipped before (so a scan that had no text layer gets OCR'd now).
    async indexFile(f) {
        if (this.state !== 'ready' || this._extracting || f.sharedVaultId || window.LLFilesStore.degraded) return;
        // The row shown in a list is a copy. Seal the result on its original.
        const file = f.id ? this.manifest.files.find(row => row.id === f.id) : f;
        if (!file || !this._textCapable(file)) return;
        await this._queueExtract(file, null, true);
    },
    async extractAllText() {
        if (this._extracting || this.state !== 'ready' || window.LLFilesStore.degraded) return;
        const session = fileText;
        const todo = this.manifest.files.filter(f => !f.trashed && !f.textRef && !f.textSkip && this._textCapable(f));
        if (!todo.length) { window.llToast?.(labels.extractNone || 'Nothing to index.'); return; }
        if (!await this.$store.confirm.ask((labels.extractConfirm || 'Index :n files for content search?').replace(':n', todo.length))) return;
        if (session !== fileText || this.state !== 'ready' || this._extracting) return;
        const results = todo.map(f => this._queueExtract(f));
        window.LLFilesStore.touch();
        const failed = (await Promise.all(results)).filter(ok => !ok).length;
        if (session === fileText) window.llToast?.(failed
            ? (labels.extractFailedOne || 'Could not index this file.') + ' (' + failed + '/' + todo.length + ')'
            : (labels.extractDone || 'Content indexing complete.'));
    },
    // One lane across manual and automatic OCR. Persist only the pending blob
    // reference inside the sealed row, never a local path, plaintext or key.
    _queueExtract(f, source = null, notify = false) {
        const session = fileText, blob = f.blob;
        f.textPending = blob;
        if (notify && f.id) window.LLFilesStore.touch();
        this._extracting = true;
        this.extractProgress ??= { done: 0, total: 0 };
        this.extractProgress.total++;
        const current = () => session === fileText && this.state === 'ready' && !window.LLFilesStore.degraded;
        return indexLane(async () => {
            try {
                if (!current() || f.blob !== blob || f.trashed || f.textPending !== blob) return false;
                const ok = await this._extractInto(f, source);
                if (notify && current()) window.llToast?.(ok ? (labels.extractOne || 'File indexed for search.')
                    : (labels.extractEmptyOne || 'No readable text found in this file.'));
                return true;
            } catch {
                if (notify && current()) window.llToast?.(labels.extractFailedOne || 'Could not index this file.');
                return false;
            } finally {
                if (current()) {
                    if (f.textPending === blob) delete f.textPending;
                    const progress = this.extractProgress;
                    if (++progress.done === progress.total) {
                        this._extracting = false;
                        this.extractProgress = null;
                    }
                    this._contentReady++;
                    if (f.id && (!this.extractProgress || progress.done % 5 === 0)) window.LLFilesStore.touch();
                }
            }
        });
    },
    // Gently decrypt extracted-text blobs into the in-memory index — ONLY when the
    // user actually searches, once per session, throttled so it never floods
    // /files/raw. Opening Files (or the contacts avatar picker, which also boots
    // this component) must not trigger it. Bumps _contentReady so the results
    // re-filter as content arrives.
    // Debounce the search: re-filtering (and rendering) the whole tree + the
    // content index on every keystroke was slow; run it ~250ms after typing
    // stops. The input keeps updating `query` for display; `_q` drives the filter.
    _debounceSearch() {
        clearTimeout(this._searchTimer);
        this._searchTimer = setTimeout(() => {
            this._q = this.query.trim().toLowerCase();
            if (this._q) this._ensureContentIndex();
        }, 250);
    },
    async _ensureContentIndex() {
        if (this._warming || this._contentWarmed) return;
        this._warming = true;
        const index = fileText;
        let failed = false;
        try {
            let n = 0;
            for (const f of (this.manifest.files || [])) {
                if (f.trashed) continue;
                if (index !== fileText) return;
                if (f.textRef && index[f.id] == null) {
                    const ref = f.textRef;
                    try {
                        const buf = await fetchDecrypt(config.rawBase, ref, f.textKey);
                        if (index !== fileText) return;
                        if (ref === f.textRef) index[f.id] = new TextDecoder().decode(buf).toLowerCase();
                    } catch { failed = true; }
                    if (++n % 10 === 0) { this._contentReady++; await new Promise(r => setTimeout(r, 150)); }
                }
            }
            if (index !== fileText) return;
            this._contentWarmed = !failed;
            this._contentReady++;
        } finally { this._warming = false; }
    },

    // url defaults to the personal upload endpoint; shared uploads pass the vault-specific URL.
    _uploadOne(file, entry, url = config.uploadUrl) {
        return new Promise((resolve, reject) => {
            const data = new FormData();
            data.append('_token', config.token);
            data.append('file', file, file.name);
            const xhr = new XMLHttpRequest();
            xhr.open('POST', url);
            xhr.setRequestHeader('Accept', 'application/json');
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            entry.state = 'uploading';
            xhr.timeout = 300000; // never let one request wedge the whole batch
            xhr.upload.onprogress = (ev) => {
                if (ev.lengthComputable) entry.progress = Math.round((ev.loaded / ev.total) * 100);
            };
            xhr.onload = () => {
                if (xhr.status === 413) { const err = new Error('quota'); err.quota = true; reject(err); return; }
                if (xhr.status < 200 || xhr.status >= 300) { reject(new Error('upload failed')); return; }
                try {
                    const id = JSON.parse(xhr.responseText).id;
                    if (!id) throw new Error('Missing blob id');
                    resolve(id);
                } catch (e) { reject(e); }
            };
            xhr.onerror = () => { const e = new Error('network'); e.unreadable = true; reject(e); };
            xhr.ontimeout = () => reject(new Error('timeout'));
            xhr.onabort = () => reject(new Error('abort'));
            try { xhr.send(data); } catch (e) { const err = new Error('read'); err.unreadable = true; reject(err); }
        });
    },

    get uploading() {
        return this.uploadBatches > 0 || this.uploads.some((u) => u.state === 'pending' || u.state === 'uploading');
    },
    get uploadErrorCount() { return this.uploads.filter((u) => u.state === 'error').length; },
    get uploadsDone() {
        return this.uploads.filter((u) => u.state === 'done' || u.state === 'error').length;
    },
    dismissUploads() {
        this.uploads = [];
    },

    // Fetch a file's ciphertext and decrypt it in the browser back to plaintext
    // bytes. Central to download + preview, so decrypting here makes every
    // consumer zero-knowledge with no per-caller change.
    // Shared files carry row.sharedVaultId; they fetch from the vault blob route
    // and decrypt under VK_folder via decryptFileWith instead of the personal VK.
    async fetchPlain(row) {
        if (row.sharedVaultId) {
            const vk = this._folderKeys[row.sharedVaultId];
            if (! vk) throw new Error('folder key not available');
            const res = await fetch(`/vaults/${row.sharedVaultId}/blobs/raw/${row.blob}`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (! res.ok) throw new Error('fetch failed');
            return window.Vault.decryptFileWith(await res.arrayBuffer(), row.encFileKey, vk);
        }
        return fetchDecrypt(config.rawBase, row.blob, row.encFileKey);
    },

    async exportDocument(row) {
        if (row?.kind !== 'file' || row.sharedVaultId || this._isSharedContext() || ! row.blob) return;
        const blob = row.blob;
        return exportToPaperless({
            file: row, labels: labels.paperless,
            confirm: (message) => this.$store.confirm.ask(message),
            unlocked: () => this.$store.vault.unlocked && row.blob === blob && ! row.sharedVaultId,
            read: () => this.fetchPlain(row),
            stream: (writable, signal) => this._writeDecrypted(row, writable, signal),
        });
    },

    async downloadFolder(row = null) {
        if (row?.shared || this._isSharedContext() || this.dl.active || !this.$store.vault.unlocked) return;
        if (window.LLFilesStore.degraded) { this.error = labels.downloadFailed; return; }
        const session = fileText;
        const manifest = this.manifest;
        if (!await this.$store.confirm.ask(labels.zipWarning)) return;
        const active = () => this.$store.vault.unlocked && this.manifest === manifest && session === fileText;
        if (!active()) return;
        this.dl = { active: true, done: 0, total: 1 };
        try {
            const tree = collectSubtree(manifest.folders, manifest.files, row?.id ?? null);
            if (!row && (tree.folders.length !== manifest.folders.length
                || tree.files.filter(f => !f.trashed).length !== manifest.files.filter(f => !f.trashed).length)) {
                throw new Error('Unreachable metadata');
            }
            this.dl.total = tree.files.filter(f => !f.trashed).length || 1;
            const archive = await folderArchive(tree, async (file, remaining) => {
                if (!active()) throw new Error('Locked');
                if (!file.blob || !file.encFileKey) throw new Error('Missing original');
                const bytes = await fetchDecrypt(config.rawBase, file.blob, file.encFileKey, Math.ceil(remaining * 1.25) + 65536);
                if (!active()) throw new Error('Locked');
                this.dl.done++;
                return bytes;
            });
            if (active()) saveBlobAs(archive, row ? 'ledgerline-files.zip' : 'ledgerline-private-files.zip', 'application/zip');
        } catch (e) {
            if (active()) this.error = e.message === 'archive limit' ? labels.zipLimit : labels.downloadFailed;
        } finally { this.dl.active = false; }
    },

    async download(row) {
        this._touchOpened(row.id);
        // Large files: stream-decrypt straight to disk (constant memory) when the
        // browser can write incrementally; otherwise fall back to whole-in-memory.
        if (window.showSaveFilePicker && (row.size || 0) > 64 * 1024 * 1024) {
            try { await this._downloadStreaming(row); return; }
            catch (e) { if (e && e.name === 'AbortError') return; /* else fall back */ }
        }
        this.dl = { active: true, done: 0, total: 1 };
        try {
            saveBlobAs(await this.fetchPlain(row), row.name, row.mime);
        } catch (e) {
            this.error = labels.downloadFailed;
        }
        this.dl.active = false;
    },

    // Constant-memory download: decrypt the framed ciphertext incrementally and
    // write each plaintext chunk to a user-chosen file, so a multi-GB download
    // never buffers in RAM. Uses the File System Access API.
    // Shared files: decrypt under VK_folder via beginDecryptWith; fetch from vault blob URL.
    async _downloadStreaming(row) {
        const handle = await window.showSaveFilePicker({ suggestedName: row.name || 'download' });
        const writable = await handle.createWritable();
        try {
            await this._writeDecrypted(row, writable);
            await writable.close();
        } catch {
            try { await writable.abort(); } catch { /* Already closed. */ }
            this.error = labels.downloadFailed;
        }
    },

    async _writeDecrypted(row, writable, signal) {
        this.dl = { active: true, done: 0, total: row.size || 1 };
        try {
            let dec;
            let rawUrl;
            if (row.sharedVaultId) {
                const vk = this._folderKeys[row.sharedVaultId];
                if (! vk) throw new Error('folder key not available');
                dec = window.Vault.beginDecryptWith(row.encFileKey, vk);
                rawUrl = `/vaults/${row.sharedVaultId}/blobs/raw/${row.blob}`;
            } else {
                dec = window.Vault.beginDecrypt(row.encFileKey);
                rawUrl = `${config.rawBase}/${row.blob}`;
            }
            const res = await fetch(rawUrl, { signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (! res.ok) throw new Error('fetch failed');
            const reader = res.body.getReader();

            // Copy each network fragment once into a reusable frame buffer.
            // Rebuilding a growing array per fragment was quadratic on slow links.
            let buffer = new Uint8Array(dec.headerLen);
            let used = 0, needed = dec.headerLen;
            let started = false, done = false;
            let received = 0, framed = dec.headerLen;
            const session = fileText;
            try {
                for (;;) {
                    const { value, done: streamDone } = await reader.read();
                    signal?.throwIfAborted();
                    if (session !== fileText) throw new Error('Vault locked');
                    if (streamDone) break;
                    received += value.length;
                    for (let offset = 0; !done && offset < value.length;) {
                        const n = Math.min(value.length - offset, needed - used);
                        buffer.set(value.subarray(offset, offset + n), used);
                        used += n;
                        offset += n;
                        if (used < needed) continue;
                        const bytes = buffer.subarray(0, needed);
                        used = 0;
                        if (!started) {
                            dec.start(bytes);
                            started = true;
                            needed = 4;
                        } else if (needed === 4) {
                            needed = new DataView(bytes.buffer).getUint32(0, true);
                            if (needed < 17 || needed > 4 * 1024 ** 2 + 17) throw new Error('Invalid frame length');
                            if (needed > buffer.length) buffer = new Uint8Array(needed);
                            framed += 4 + needed;
                        } else {
                            const { message, final } = dec.pull(bytes);
                            signal?.throwIfAborted();
                            if (message.length) { await writable.write(message); this.dl.done += message.length; }
                            needed = 4;
                            done = final;
                        }
                    }
                    if (done && received > padmeSize(framed)) throw new Error('Invalid stream padding');
                }
            } catch (error) {
                try { await reader.cancel(); } catch { /* Preserve the original failure. */ }
                throw error;
            }
            if (!done || (received !== framed && received !== padmeSize(framed))) throw new Error('Incomplete file');
        } finally {
            this.dl.active = false;
        }
    },

    isPdf(row) {
        return row?.kind === 'file' && (row.mime === 'application/pdf' || /\.pdf$/i.test(row.name || ''));
    },

    isZip(row) {
        return row?.kind === 'file' && (row.mime === 'application/zip'
            || /\.(zip|tar|tgz|tbz2)$/i.test(row.name || '') || /\.tar\.(gz|bz2)$/i.test(row.name || ''));
    },

    isImage(row) {
        return row?.kind === 'file' && (row.mime || '').startsWith('image/');
    },

    setLayout(l) {
        this.layout = l;
        try { localStorage.setItem('ll-files-layout', l); } catch (e) { /* ignore */ }
    },

    // Sort from a column header: same column flips direction, a new one starts
    // ascending.
    sortBy(key) {
        if (this.sortKey === key) { this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc'; } else { this.sortKey = key; this.sortDir = 'asc'; }
    },
    sortArrow(key) {
        return this.sortKey === key ? (this.sortDir === 'asc' ? '↑' : '↓') : '';
    },

    /* ---- Preview & editor (all in the browser, nothing readable leaves it) ---- */

    async openFile(row) {
        this._touchOpened(row.id);
        this.dl = { active: true, done: 0, total: 1 };
        try {
            const plain = await this.fetchPlain(row);
            this.dl.active = false;
            if (this.state === 'locked') return;
            const mime = row.mime || 'application/octet-stream';

            // SVG is the one "image" type that can carry markup/external refs;
            // never render it inline — let it fall through to download.
            if (mime.startsWith('image/') && ! mime.includes('svg')) {
                this.viewer = { open: true, kind: 'image', src: URL.createObjectURL(new Blob([plain], { type: mime })), row, saving: false, saved: false };
                return;
            }
            if (mime === 'application/pdf') {
                this.viewer = { open: true, kind: 'pdf', src: URL.createObjectURL(new Blob([plain], { type: mime })), row, saving: false, saved: false };
                return;
            }
            if (mime.startsWith('video/')) {
                this.viewer = { open: true, kind: 'video', src: URL.createObjectURL(new Blob([plain], { type: mime })), row, saving: false, saved: false };
                return;
            }
            if (mime.startsWith('audio/')) {
                this.viewer = { open: true, kind: 'audio', src: URL.createObjectURL(new Blob([plain], { type: mime })), row, saving: false, saved: false };
                return;
            }
            // Editable text: valid UTF-8 and reasonably small.
            if (row.size <= 2 * 1024 * 1024) {
                try {
                    const text = new TextDecoder('utf-8', { fatal: true }).decode(plain);
                    this.viewer = { open: true, kind: 'text', src: '', row, saving: false, saved: false };
                    this.$nextTick(() => this.mountEditor(text, row.name));
                    return;
                } catch (e) { /* binary: fall through */ }
            }
            this.viewer = { open: true, kind: 'none', src: '', row, saving: false, saved: false };
        } catch (e) {
            this.dl.active = false;
            this.error = labels.downloadFailed;
        }
    },

    // Images in the current view, in display order — the slideshow set.
    get viewerImages() {
        return this.rows.filter((r) => r.kind === 'file' && (r.mime || '').startsWith('image/'));
    },

    // Position of the open image within that set (-1 if not an image view).
    get viewerIndex() {
        if (this.viewer.kind !== 'image' || ! this.viewer.row) return -1;
        const key = this.rowKey(this.viewer.row);
        return this.viewerImages.findIndex((r) => this.rowKey(r) === key);
    },

    // More than one image ⇒ offer prev/next navigation.
    get viewerHasGallery() {
        return this.viewer.kind === 'image' && this.viewerImages.length > 1;
    },

    // Step to another image, wrapping around so every image is reachable.
    viewerStep(dir) {
        const imgs = this.viewerImages;
        if (imgs.length < 2) return;
        const i = this.viewerIndex;
        if (i < 0) return;
        const next = imgs[(i + dir + imgs.length) % imgs.length];
        if (this.viewer.src) URL.revokeObjectURL(this.viewer.src);
        this.openFile(next);
    },

    async mountEditor(text, filename) {
        const { EditorView, EditorState, Compartment, LanguageDescription, languages, basicSetup } = await loadCodeMirror();
        if (! this.languageOptions.length) {
            this.languageOptions = languages.map((l) => l.name).sort((a, b) => a.localeCompare(b));
        }
        this.langComp = new Compartment();
        this.editorView = new EditorView({
            parent: this.$refs.viewerEditor,
            state: EditorState.create({
                doc: text,
                extensions: [
                    basicSetup,
                    this.langComp.of([]),
                    EditorView.theme({ '&': { height: '60vh' }, '.cm-scroller': { overflow: 'auto' } }),
                ],
            }),
        });
        const detected = filename ? LanguageDescription.matchFilename(languages, filename) : null;
        if (detected) {
            this.applyEditorLanguage(detected);
        }
    },

    onEditorLanguageChange() {
        const desc = cmModule?.languages.find((l) => l.name === this.editorLang);
        desc ? this.applyEditorLanguage(desc) : this.editorView.dispatch({ effects: this.langComp.reconfigure([]) });
    },

    applyEditorLanguage(desc) {
        this.editorLang = desc.name;
        desc.load().then((support) => this.editorView.dispatch({ effects: this.langComp.reconfigure(support) }));
    },

    // Save the edited text: upload a NEW file blob, point the row at it, then
    // discard the old blob — an atomic swap from the manifest's viewpoint.
    // Shared files: encrypt under VK_folder, upload to vault blob URL.
    async saveText() {
        const row = this.viewer.row;
        if (! this.editorView || ! row) return;
        if (! this._canEditActive()) return;
        this.viewer.saving = true;
        this.viewer.saved = false;
        try {
            const text = this.editorView.state.doc.toString();
            const bytes = new TextEncoder().encode(text);

            // Zero-knowledge: encrypt the edited bytes with a FRESH per-file key
            // (exactly like upload) and upload only the ciphertext. Uploading raw
            // bytes here would leak plaintext to the server AND leave the manifest
            // row's old wrapped key stale, making the file undecryptable.
            let enc, uploadUrl;
            if (row.sharedVaultId) {
                const vk = this._folderKeys[row.sharedVaultId];
                if (! vk) throw new Error('folder key not available');
                enc = window.Vault.encryptContentWith(bytes, { name: row.name, mime: row.mime || 'text/plain' }, vk);
                uploadUrl = `/vaults/${row.sharedVaultId}/blobs/upload`;
            } else {
                enc = window.Vault.encryptContent(bytes, { name: row.name, mime: row.mime || 'text/plain' });
                uploadUrl = config.uploadUrl;
            }
            const data = new FormData();
            data.append('_token', config.token);
            data.append('file', new File([enc.blob], 'blob.enc', { type: 'application/octet-stream' }));
            const res = await fetch(uploadUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: data,
            });
            if (! res.ok) throw new Error('upload failed');
            const { id } = await res.json();

            if (row.sharedVaultId) {
                const vaultId = row.sharedVaultId;
                const entry = (this.sharedTree[vaultId]?.files ?? []).find((f) => f.id === row.id);
                if (entry) {
                    const oldBlob = entry.blob;
                    if (oldBlob && oldBlob !== id) {
                        entry.versions = entry.versions ?? [];
                        entry.versions.unshift({ id: crypto.randomUUID(), blob: oldBlob, encFileKey: entry.encFileKey, size: entry.size, mime: entry.mime, name: entry.name, created: new Date().toISOString() });
                        this._trimVersions(entry);
                        this._logActivity(entry, 'version');
                    }
                    entry.blob = id;
                    entry.size = bytes.length;
                    entry.encFileKey = enc.encFileKey;
                    await this._saveFolder(vaultId, { op: 'upsertFile', item: entry });
                }
            } else {
                const entry = this.manifest.files.find((f) => f.id === row.id);
                if (entry) {
                    // Snapshot the outgoing blob as a version (kept + decryptable via
                    // its own wrapped key) before pointing the row at the new blob,
                    // then cap the history — the overflow blobs are reclaimed.
                    const oldBlob = entry.blob;
                    if (oldBlob && oldBlob !== id) {
                        entry.versions = entry.versions ?? [];
                        entry.versions.unshift({ id: crypto.randomUUID(), blob: oldBlob, encFileKey: entry.encFileKey, size: entry.size, mime: entry.mime, name: entry.name, created: new Date().toISOString() });
                        this._trimVersions(entry);
                        this._logActivity(entry, 'version');
                    }
                    entry.blob = id;
                    entry.size = bytes.length;
                    entry.encFileKey = enc.encFileKey; // the new blob's wrapped key
                    this._invalidateText(entry);
                }
                this.persist();
            }

            row.blob = id;
            row.size = bytes.length;
            row.encFileKey = enc.encFileKey;
            this.viewer.saved = true;
            this.refreshUsage();
        } catch (e) {
            this.error = labels.saveFailed;
        }
        this.viewer.saving = false;
    },

    closeViewer() {
        if (this.viewer.src) {
            URL.revokeObjectURL(this.viewer.src);
        }
        if (this.editorView) {
            this.editorView.destroy();
            this.editorView = null;
        }
        this.viewer = { open: false, kind: 'none', src: '', row: null, saving: false, saved: false };
    },

    /* ---- Shared-folder create / share / accept / members / delete ---- */
    /* Mirrors passwords.js createSharedVault / share dialog / acceptInvite /
       openManageMembers / removeMember / deleteSharedVault / _deleteSharedVaultNow.
       Folder-specific differences:
         - POST /vaults sends kind:'folder'
         - sealed manifest shape is {name, folders:[], files:[]} not {name, items:[]}
         - re-seal on rotate uses sharedTree[vaultId] not sharedItems[vaultId]
         - TOFU knownFingerprints lives in the sharing store (window.LLModuleStore.sharing.data) */

    async createSharedFolder(name) {
        const folderName = (name || '').trim();
        if (! folderName) return;
        try {
            const vk = await VaultShareCrypto.newVaultKey();
            const idk = await Vault.ensureIdentityKeys();
            const wrapped = await VaultShareCrypto.wrapVaultKeyFor(vk, idk.pub, idk.mlkemEk);
            const { id } = await apiRequest('POST', '/vaults', { wrapped_vault_key: wrapped, kind: 'folder' });
            // atob decodes standard base64 (ORIGINAL variant), matching vault.js's
            // base64_variants.ORIGINAL encoding. unb64 is not exported from vault.js.
            const vkBytes = Uint8Array.from(atob(vk), (c) => c.charCodeAt(0));
            const manifest = { name: folderName, folders: [], files: [] };
            const sealed = await VaultShareCrypto.sealVaultManifest(manifest, vkBytes);
            const res = await apiRequest('PUT', '/vaults/' + id + '/store', { sealed_manifest: sealed, expected_version: 0 });
            const version = (res && typeof res.version === 'number') ? res.version : 1;
            this._folderKeys[id] = vkBytes;
            this._folderVersion[id] = version;
            // Seed the rebase base so the first 409 doesn't fall back to base=server
            // (which drops a concurrent member's records as phantom deletions, #15).
            this._folderBase[id] = jsonClone(manifest);
            this.sharedTree[id] = { folders: [], files: [] };
            this.sharedFolders.push({ id, vaultId: id, name: folderName, role: 'manage', version });
        } catch (e) {
            window.llToast(labels.saveFailed || '');
        }
    },

    // Convert a PERSONAL folder in place into a shared folder: create the vault,
    // migrate the subtree's blobs (re-wrap each per-file key under VK_folder, the
    // ciphertext bytes are unchanged), seal the shared manifest, then free the
    // personal blobs. Client-side only — the server never sees plaintext/VK_folder.
    // Returns the new vaultId. On failure, aborts and leaves the personal folder intact.
    async convertFolderToShared(folderId) {
        const root = this.manifest.folders.find((f) => f.id === folderId);
        if (! root) throw new Error('folder not found');
        const { folders: subFolders, files: subFiles } = collectSubtree(this.manifest.folders, this.manifest.files, folderId);

        // 1. New vault + VK_folder.
        const vkB64 = await VaultShareCrypto.newVaultKey();
        const idk = await Vault.ensureIdentityKeys();
        const wrapped = await VaultShareCrypto.wrapVaultKeyFor(vkB64, idk.pub, idk.mlkemEk);
        const { id: vaultId } = await apiRequest('POST', '/vaults', { wrapped_vault_key: wrapped, kind: 'folder' });
        const vkBytes = Uint8Array.from(atob(vkB64), (c) => c.charCodeAt(0));

        const uploadedBlobs = []; // shared blob ids, for rollback on failure
        try {
            // 2. Migrate each file blob: fetch ciphertext, re-wrap key under VK_folder, re-upload.
            // Ciphertext bytes are identical to the personal blob — only the key wrapping changes.
            const newFiles = [];
            for (const file of subFiles) {
                const rawKey = window.Vault.unwrapContentKey(file.encFileKey); // unwrap under personal VK
                const encFileKey = window.Vault.sealContentKeyWith(rawKey, vkBytes); // re-wrap under VK_folder
                const cipher = await fetchBlobBuffer(`${config.rawBase}/${file.blob}`); // raw ciphertext (unchanged)
                const form = new FormData();
                form.append('file', new Blob([cipher], { type: 'application/octet-stream' }), 'blob');
                const up = await apiRequest('POST', '/vaults/' + vaultId + '/blobs/upload', form);
                uploadedBlobs.push(up.id);
                newFiles.push({ ...file, blob: up.id, encFileKey, textRef: undefined, embRef: undefined, versions: [] });
            }

            // 3. Seal + PUT the shared manifest at version 0.
            const manifest = { name: root.name, folders: subFolders, files: newFiles };
            const sealed = await VaultShareCrypto.sealVaultManifest(manifest, vkBytes);
            const res = await apiRequest('PUT', '/vaults/' + vaultId + '/store', { sealed_manifest: sealed, expected_version: 0 });
            this._folderKeys[vaultId] = vkBytes;
            this._folderVersion[vaultId] = (res && typeof res.version === 'number') ? res.version : 1;
            this._folderBase[vaultId] = jsonClone(manifest); // #15 rebase base
            this.sharedTree[vaultId] = { folders: subFolders, files: newFiles };
            this.sharedFolders.push({ id: vaultId, vaultId, name: root.name, role: 'manage', version: this._folderVersion[vaultId] });
        } catch (e) {
            // Rollback: delete uploaded shared blobs + the vault; personal folder stays intact.
            for (const b of uploadedBlobs) { try { await apiRequest('DELETE', '/vaults/' + vaultId + '/blobs/' + b); } catch (_) {} }
            try { await apiRequest('DELETE', '/vaults/' + vaultId); } catch (_) {}
            throw e;
        }

        // 4. Remove the migrated subtree from the personal manifest, then DURABLY persist
        // before freeing the old personal blobs. Freeing on a fire-and-forget touch()
        // would leave a reloaded (un-persisted) personal manifest referencing blobs that
        // were already reclaimed — 404s. Await the flush and confirm it landed first
        // (mirrors convertSharedToPersonal).
        const keepFolderIds = new Set(subFolders.map((f) => f.id));
        const oldBlobs = subFiles.flatMap((f) => [f.blob, f.textRef, f.embRef, ...(f.versions ?? []).map((v) => v.blob)].filter(Boolean));
        const prevFolders = this.manifest.folders;
        const prevFiles = this.manifest.files;
        window.LLFilesStore.data.fileFolders = prevFolders.filter((f) => ! keepFolderIds.has(f.id));
        window.LLFilesStore.data.files = prevFiles.filter((f) => ! keepFolderIds.has(f.folder ?? null));
        this.manifest.folders = window.LLFilesStore.data.fileFolders;
        this.manifest.files = window.LLFilesStore.data.files;

        let saveOk = true;
        const prevOnError = window.LLFilesStore._onError;
        window.LLFilesStore._onError = () => { saveOk = false; };
        try { await window.LLFilesStore.flush(); } finally { window.LLFilesStore._onError = prevOnError; }
        if (! saveOk || window.LLFilesStore.degraded) {
            // Personal write didn't land — restore the subtree and DO NOT free its blobs.
            // The shared vault already holds re-uploaded copies, so the files are safe; the
            // personal side simply stays as it was until the next attempt.
            window.LLFilesStore.data.fileFolders = prevFolders;
            window.LLFilesStore.data.files = prevFiles;
            this.manifest.folders = prevFolders;
            this.manifest.files = prevFiles;
        } else {
            this._freeBlobs(oldBlobs); // safe: personal manifest durably no longer references them
        }

        return vaultId;
    },

    // Reverse of convertFolderToShared: turn a shared folder the user OWNS back
    // into a private folder. Pull each file's ciphertext out of the shared vault,
    // re-wrap its per-file key under the personal VK (bytes unchanged), upload to
    // the personal store, recreate the subtree under a new personal root folder
    // (named after the shared folder), then DELETE the shared vault (revoking all
    // members + freeing its blobs). Client-side only — the server never sees
    // plaintext or a vault key. Owner-only (UI gates on `owned`). On any failure
    // before the vault delete, the personal uploads are freed and the vault stays.
    async convertSharedToPersonal(vaultId) {
        const sf = this.sharedFolders.find((f) => f.vaultId === vaultId);
        if (! sf || ! sf.owned) return; // owner-only
        if (! await this.$store.confirm.ask(labels.toPrivateConfirm || '')) return;
        const vk = this._folderKeys[vaultId];
        const tree = this.sharedTree[vaultId];
        if (! vk || ! tree) return;

        // New personal root folder named after the shared folder; shared root
        // folders (parent == null) re-parent to it, deeper folders keep their link.
        const rootId = window.LLFilesStore.newId();
        const newRoot = { id: rootId, name: sf.name || '', parent: null };
        const newFolders = (tree.folders || []).map((f) => ({ ...f, parent: f.parent == null ? rootId : f.parent }));

        const uploaded = []; // personal blob ids, for rollback
        const newFiles = [];
        try {
            for (const file of (tree.files || [])) {
                const rawKey = window.Vault.unwrapContentKeyWith(file.encFileKey, vk); // unwrap under VK_folder
                const encFileKey = window.Vault.sealContentKeyWith(rawKey, window.Vault.vk); // re-wrap under personal VK
                const cipher = await fetchBlobBuffer('/vaults/' + vaultId + '/blobs/raw/' + file.blob); // shared ciphertext (unchanged)
                const form = new FormData();
                form.append('file', new Blob([cipher], { type: 'application/octet-stream' }), 'blob');
                const up = await apiRequest('POST', config.uploadUrl, form);
                uploaded.push(up.id);
                newFiles.push({ ...file, blob: up.id, encFileKey, folder: file.folder ?? rootId });
            }
        } catch (e) {
            try { this._freeBlobs(uploaded); } catch (_) {}
            this.error = (e && e.message) || String(e);
            return;
        }

        // Snapshot the personal manifest so we can roll back if the durable write fails.
        const prevFolders = this.manifest.folders;
        const prevFiles = this.manifest.files;

        // Commit to the personal manifest.
        window.LLFilesStore.data.fileFolders = [...prevFolders, newRoot, ...newFolders];
        window.LLFilesStore.data.files = [...prevFiles, ...newFiles];
        this.manifest.folders = window.LLFilesStore.data.fileFolders;
        this.manifest.files = window.LLFilesStore.data.files;

        // The shared vault is the ONLY durable copy of these files. Persist the
        // personal manifest DURABLY (await flush, not a fire-and-forget debounced
        // touch) and confirm success BEFORE deleting the vault — otherwise a tab
        // close or failed PUT between the two would destroy the folder permanently.
        let saveOk = true;
        const prevOnError = window.LLFilesStore._onError;
        window.LLFilesStore._onError = () => { saveOk = false; };
        try { await window.LLFilesStore.flush(); } finally { window.LLFilesStore._onError = prevOnError; }
        if (! saveOk || window.LLFilesStore.degraded) {
            // Personal write did not land — restore the manifest and free the personal
            // blobs; the shared vault (and its files) stays intact.
            window.LLFilesStore.data.fileFolders = prevFolders;
            window.LLFilesStore.data.files = prevFiles;
            this.manifest.folders = prevFolders;
            this.manifest.files = prevFiles;
            try { this._freeBlobs(uploaded); } catch (_) {}
            this.error = labels.convertFailed || 'Could not save — the shared folder was kept.';
            return;
        }

        // Personal copy is durable — now safe to delete the shared vault (cascades
        // members + shared blobs) + clean local state.
        try { await apiRequest('DELETE', '/vaults/' + vaultId); } catch (_) {}
        this.sharedFolders = this.sharedFolders.filter((f) => f.vaultId !== vaultId);
        delete this.sharedTree[vaultId];
        delete this._folderKeys[vaultId];
        delete this._folderVersion[vaultId];
        if (this.activeShared === vaultId) { this.activeShared = null; this.cwd = rootId; }
    },

    openShareFolderDialog(vaultId) {
        this.shareFolderDialog = recipientDialog(vaultId, true);
    },
    closeShareFolderDialog() { this.shareFolderDialog = { ...this.shareFolderDialog, open: false }; },

    // ---- Unified share dialog methods ----
    openUnifiedShare(row) {
        const isFolder = row.kind === 'folder';
        // A shared-folder row already has a vaultId; a personal folder converts on first invite.
        const vaultId = (isFolder && row.vaultId) ? row.vaultId : null;
        // For a shared folder (has vaultId) default to People; for files default to Link.
        // Personal (not-yet-shared) folders also default to People (shows the enable button).
        const tab = (isFolder && vaultId) ? 'people' : (isFolder ? 'people' : 'link');
        this.unifiedShare = { open: true, row, isFolder, vaultId, tab };
        // Populate share state for the Link tab without triggering the old standalone dialog.
        this.openShare(row);
        this.share.open = false; // unified dialog owns the UI; old standalone dialog must not open
        if (vaultId) this.openManageFolderMembers(vaultId); // load members for the People tab
        // Reset the invite sub-state for a clean dialog.
        this.shareFolderDialog = recipientDialog(vaultId);
    },
    closeUnifiedShare() {
        this.unifiedShare = { ...this.unifiedShare, open: false };
        this.closeShare();
    },
    // Step 1 for a personal (not-yet-shared) folder: confirm + convert, then reveal the invite form.
    async enableSharing() {
        if (! await this.$store.confirm.ask(labels.convertConfirm || '')) return;
        let vaultId;
        try { vaultId = await this.convertFolderToShared(this.unifiedShare.row.id); }
        catch (e) { this.error = (e && e.message) || String(e); return; }
        this.unifiedShare.vaultId = vaultId;
        this.shareFolderDialog.vaultId = vaultId;
        this.activeShared = null; // stay at root; the folder now appears as shared
        this.openManageFolderMembers(vaultId);
    },
    // Invite handler for the People tab (only called once vaultId is set).
    async unifiedInvite() {
        const vaultId = this.unifiedShare.vaultId;
        if (! vaultId) return; // enableSharing() must run first
        // Use the existing invite flow: shareFolderDialog already has the vaultId.
        this.shareFolderDialog.vaultId = vaultId;
        await this.confirmShareFolder();
    },

    async lookUpFolderRecipient() {
        return resolveRecipient(this.shareFolderDialog, labels);
    },
    async confirmShareFolder() {
        const d = this.shareFolderDialog;
        if (!d.resolved || d.sharing || !['new', 'verified'].includes(d.fingerprintStatus)) return;
        if (d.fingerprintStatus === 'new') {
            // Store fingerprint in the sharing store on confirmation.
            if (! window.LLModuleStore.sharing.loaded) await window.LLModuleStore.sharing.load();
            const store = window.LLModuleStore.sharing.data;
            store.knownFingerprints = store.knownFingerprints || {};
            store.knownFingerprints[d.resolved.user_id] = d.resolved.fingerprint;
            // Persist the updated sharing store so the fingerprint is durably stored.
            if (!await window.LLModuleStore.sharing.flush()) {
                window.LLModuleStore.sharing.reset();
                d.notice = labels.saveFailed || '';
                d.resolved = null;
                return;
            }
        }
        d.sharing = true; d.notice = '';
        try {
            const vkBytes = this._folderKeys[d.vaultId];
            if (! vkBytes) { d.notice = labels.saveFailed || ''; return; }
            const expectedVersion = this._folderVersion[d.vaultId] ?? 0;
            const vkB64 = btoa(String.fromCharCode(...new Uint8Array(vkBytes)));
            const wrapped = await VaultShareCrypto.wrapVaultKeyFor(vkB64, d.resolved.public_key, d.resolved.mlkem_public_key);
            const res = await fetch('/vaults/' + d.vaultId + '/members', {
                method: 'POST',
                headers: jsonHeaders(),
                body: JSON.stringify({ user_id: d.resolved.user_id, role: this._clientToServerRole(d.role), wrapped_vault_key: wrapped, recipient_fingerprint: d.resolved.fingerprint, expected_version: expectedVersion }),
            });
            if (res.status === 409) {
                await this._loadSharedFolders();
                d.notice = labels.saveConflict || '';
                return;
            }
            if (res.status === 422 || (res.status >= 300 && res.status < 500)) {
                const body = await res.json().catch(() => ({}));
                if (res.status === 422 && body && Object.keys(body).length) {
                    d.notice = labels.alreadyMember || '';
                } else {
                    d.notice = labels.saveFailed || '';
                }
                return;
            }
            if (! res.ok) { d.notice = labels.saveFailed || ''; return; }
            d.notice = labels.inviteSent || '';
            d.resolved = null; d.identifier = '';
        } finally { d.sharing = false; }
    },

    async acceptFolderInvite(inv) {
        const id = await Vault.ensureIdentityKeys();
        // Verify the wrapped key actually decrypts before accepting.
        try {
            await VaultShareCrypto.unwrapVaultKey(inv.wrapped_vault_key, id.sk, id.mlkemSeed);
        } catch (_e) {
            window.llToast(labels.inviteInvalid || '');
            return;
        }
        try {
            await apiRequest('POST', '/vaults/' + inv.vault_id + '/members/' + inv.member_id + '/accept');
            this.pendingFolderInvites = this.pendingFolderInvites.filter((p) => p.member_id !== inv.member_id);
            await this._loadSharedFolders();
        } catch (_e) {
            window.llToast(labels.saveFailed || '');
        }
    },

    // Open the manage-members panel for a shared folder: fetch current member list.
    async openManageFolderMembers(vaultId) {
        this.managingFolderVaultId = vaultId;
        this.managingFolderVaultMembers = [];
        this.managingFolderVaultLoading = true;
        try {
            const members = await apiRequest('GET', '/vaults/' + vaultId + '/members');
            this.managingFolderVaultMembers = Array.isArray(members) ? members : [];
        } catch (_e) {
            window.llToast(labels.saveFailed || '');
        } finally {
            this.managingFolderVaultLoading = false;
        }
    },

    // Change the role of an existing member (manager only).
    async changeFolderMemberRole(memberId, newRole) {
        const vaultId = this.managingFolderVaultId;
        if (! vaultId) return;
        try {
            // Fix 3: use apiRequest for a single audited CSRF/header path, consistent with other member ops.
            await apiRequest('PATCH', '/vaults/' + vaultId + '/members/' + memberId, { role: this._clientToServerRole(newRole) });
            this.managingFolderVaultMembers = this.managingFolderVaultMembers.map((m) =>
                m.id === memberId ? { ...m, role: this._clientToServerRole(newRole) } : m,
            );
        } catch (_e) {
            window.llToast(labels.saveFailed || '');
        }
    },

    // Remove a member from a shared folder via atomic key rotation.
    // Generates a new VK_folder, re-seals the tree for all remaining active and invited members,
    // and atomically replaces the sealed manifest + removes the revoked member.
    async removeFolderMember(memberId, _memberUserId) {
        if (! await this.$store.confirm.ask(labels.removeMemberConfirm || '')) return;
        const vaultId = this.managingFolderVaultId;
        if (! vaultId) return;
        const vkBytes = this._folderKeys && this._folderKeys[vaultId];
        if (! vkBytes) { window.llToast(labels.saveFailed || ''); return; }
        const active = () => this.$store.vault.unlocked && this._folderKeys[vaultId] === vkBytes;
        if (!active()) return;
        this.rotatingFolderKeys = true;
        try {
            const expectedVersion = this._folderVersion[vaultId] ?? 0;
            const folder = this.sharedFolders.find((candidate) => candidate.vaultId === vaultId);
            const tree = this.sharedTree[vaultId];
            if (!tree) throw new Error('Shared folder is not loaded');
            const manifest = jsonClone({ name: folder?.name ?? '', folders: tree.folders, files: tree.files });
            // Remaining members, including pending invitations.
            const remaining = this.managingFolderVaultMembers.filter(
                (m) => m.id !== memberId && ['active', 'pending'].includes(m.status),
            );
            // Generate a new vault key for forward secrecy.
            const newVkB64 = await VaultShareCrypto.newVaultKey();
            const newVkBytes = Uint8Array.from(atob(newVkB64), (c) => c.charCodeAt(0));
            // Re-wrap the new vault key for each remaining member.
            await VaultShareCrypto.verifyMembers(remaining);
            const members = await Promise.all(remaining.map(async (m) => ({
                user_id: m.user_id,
                wrapped_vault_key: await VaultShareCrypto.wrapVaultKeyFor(newVkB64, m.public_key, m.mlkem_public_key),
            })));
            // The folder manifest and each current or historical content-key wrap
            // use the folder key. Rotate both layers before publishing the root.
            for (const file of manifest.files) {
                for (const version of [file, ...(file.versions ?? [])]) {
                    if (!version.blob) continue;
                    const rawKey = Vault.unwrapContentKeyWith(version.encFileKey, vkBytes);
                    try {
                        version.encFileKey = Vault.sealContentKeyWith(rawKey, newVkBytes);
                    } finally {
                        rawKey.fill(0);
                    }
                }
            }
            const sealed = await VaultShareCrypto.sealVaultManifest(manifest, newVkBytes);
            if (!active()) return;
            const res = await fetch('/vaults/' + vaultId + '/rotate', {
                method: 'POST',
                headers: jsonHeaders(),
                body: JSON.stringify({ sealed_manifest: sealed, expected_version: expectedVersion, members, remove_member_id: memberId }),
            });
            if (!active()) return;
            if (res.status === 409) {
                // Version conflict: reload folder state and let the caller retry.
                await this._loadSharedFolders();
                this.managingFolderVaultMembers = await apiRequest('GET', `/vaults/${vaultId}/members`);
                window.llToast(labels.saveConflict || '');
                return;
            }
            if (! res.ok) { window.llToast(labels.saveFailed || ''); return; }
            const { version } = await res.json();
            if (!active()) return;
            // Update in-memory state with the new key and version.
            this._folderKeys[vaultId] = newVkBytes;
            this._folderVersion[vaultId] = version;
            this.sharedTree[vaultId] = { folders: manifest.folders, files: manifest.files };
            this.managingFolderVaultMembers = this.managingFolderVaultMembers.filter((m) => m.id !== memberId);
            window.llToast(labels.memberRemoved || '');
        } catch (_e) {
            window.llToast(labels.saveFailed || '');
        } finally {
            this.rotatingFolderKeys = false;
        }
    },

    // Delete a shared folder permanently (manager only), WITHOUT a confirm prompt —
    // shared by the per-folder delete button and any reset path.
    async _deleteSharedFolderNow(vaultId) {
        await postForm('/vaults/' + vaultId, null, 'DELETE');
        this.sharedFolders = this.sharedFolders.filter((sf) => sf.vaultId !== vaultId);
        delete this.sharedTree[vaultId];
        delete this._folderKeys[vaultId];
        delete this._folderVersion[vaultId];
        if (this.activeShared === vaultId) this.activeShared = null;
        if (this.managingFolderVaultId === vaultId) this.managingFolderVaultId = null;
    },

    async deleteSharedFolder(vaultId) {
        if (! await this.$store.confirm.ask(labels.deleteVaultConfirm || '')) return;
        try { await this._deleteSharedFolderNow(vaultId); }
        catch (_e) { window.llToast(labels.saveFailed || ''); }
    },
});
