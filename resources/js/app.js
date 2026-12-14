import Alpine, { loadViewBindings } from './shared/alpine-expressions';
import './shared/secret-link';
import dialog from './shared/dialog';
import intersect from '@alpinejs/intersect';
import { Vault, ShareCrypto } from './vault';
import privateAvatar from './components/private-avatar';
import accountAvatar from './components/account-avatar';
import vaultPanel from './components/vault-panel';
import { buildModuleStores } from './shared/module-store';
import { makeShardedStore } from './shared/sharded-store';
import health from './components/health';
import mailKeys from './components/mail-keys';
import todos from './components/todos';
import notes from './components/notes';
import bookmarks from './components/bookmarks';
import toastHub from './components/toast-hub';
import cropModal from './components/crop-modal';
import backupRuns from './components/backup-runs';
import devicePairing from './components/device-pairing';
import companySettings from './components/company-settings';
import notificationBell from './components/notification-bell';
import dashboard from './components/dashboard';
import pwStrength from './components/pw-strength';
import tagSelect from './components/tag-select';

// After a redeploy, Vite regenerates every chunk hash and the old chunks are
// gone. A still-open tab holding the previous bundle then 404s when it lazily
// imports a chunk (map/leaflet, markdown, libsodium…). Offer to reload to pick up
// the fresh assets. A short cooldown prevents a reload loop if the failure is
// genuinely persistent.
window.addEventListener('vite:preloadError', () => {
    const last = Number(sessionStorage.getItem('ll-chunk-reload') || 0);
    if (Date.now() - last > 10000) {
        sessionStorage.setItem('ll-chunk-reload', String(Date.now()));
        const message = document.querySelector('meta[name="reload-confirm"]')?.content;
        if (message && window.confirm(message)) window.location.reload();
    }
});

await loadViewBindings().catch(error => {
    window.dispatchEvent(new Event('vite:preloadError'));
    throw error;
});

// Zero-knowledge encryption vault (client-side crypto for the Files module).
// Exposed globally so the vault UI + files component can lock/unlock/encrypt.
// The reactive Alpine.store('vault') boots it (restores the cached key) on init.
window.Vault = Vault;
window.ShareCrypto = ShareCrypto;

/**
 * Per-module opaque zero-knowledge store registry (Store v3 split). Each module
 * (notes/todos/bookmarks/contacts/invoices/passwords/health/sharing) has its OWN
 * sealed row at /store/<module>, so a write to one never re-seals the others; the
 * server only stores/returns ciphertext + a version. Each store loads + decrypts
 * once, holds it in memory, and saves (debounced, sealed, optimistic version) on
 * change. Files + gallery have their own sharded stores (below); binary content
 * stays as separate opaque blobs.
 */
window.LLModuleStore = buildModuleStores();

// Separate sealed store for the gallery index (photos/albums/people), kept apart
// from the module stores so gallery churn never re-seals notes/todos.
// Store v3 (spec §4.1/§5.1): a small sealed pointer-table root + content-addressed
// id-bucketed photo shards + albums/people collection blobs. Same sharded engine
// as Files (shared/sharded-store.js) — see there for the full mechanics.
window.LLGalleryStore = makeShardedStore({
    prefix: '/gallery',
    recordKey: 'photos',
    collections: [
        { key: 'albums', rootRef: 'albumsRef', rootKey: 'albumsKey', rootHash: 'albumsHash' },
        { key: 'people', rootRef: 'peopleRef', rootKey: 'peopleKey', rootHash: 'peopleHash' },
    ],
});

// Files sharded store (Store v3 §4.2/A10b): Files graduates out of the monolith
// into its own sharded sealed store, identical engine to the gallery — root
// pointer table + content-addressed id-bucketed record shards + a fileFolders
// collection blob. File CONTENT stays as separate opaque blobs (the files ledger).
window.LLFilesStore = makeShardedStore({
    prefix: '/files',
    recordKey: 'files',
    collections: [
        { key: 'fileFolders', rootRef: 'foldersRef', rootKey: 'foldersKey', rootHash: 'foldersHash' },
    ],
});

// Notes graduated to a sharded store (merge-safety spec §3b) — id-bucket shards so
// concurrent edits to different notes never conflict. No collection blobs.
window.LLNotesStore = makeShardedStore({
    prefix: '/notes',
    recordKey: 'notes',
    collections: [],
});

// Passwords graduated to a sharded store too (spec §3b) — the extension mirrors it.
// secrets = shard records; secretFolders = one collection blob (like files/folders).
window.LLPasswordsStore = makeShardedStore({
    prefix: '/passwords',
    recordKey: 'secrets',
    collections: [
        { key: 'secretFolders', rootRef: 'foldersRef', rootKey: 'foldersKey', rootHash: 'foldersHash' },
    ],
});

// Invoices graduated to a sharded store too (spec §3b) — they grow with sending/import
// and must stay loss-safe for tax records. Each invoice is one shard record; numbering
// safety is derived client-side from the invoices, not a store scalar (see invoices.js).
window.LLInvoicesStore = makeShardedStore({
    prefix: '/invoices',
    recordKey: 'invoices',
    // Payment methods (bank accounts, cards, …) and imported bank transactions live
    // sealed in the finance store as collection blobs — sensitive (IBAN/statements), so
    // zero-knowledge like invoices. Transactions are re-sealed only when they change.
    // NOTE (cross-client invariant): every client MUST declare EVERY collection here, or
    // its save() drops the undeclared collection's root refs → data loss. iOS/Go/Android
    // must mirror this list (passthrough is fine — load + preserve, no UI needed).
    collections: [
        { key: 'paymentMethods', rootRef: 'payRef', rootKey: 'payKey', rootHash: 'payHash' },
        { key: 'transactions', rootRef: 'txRef', rootKey: 'txKey', rootHash: 'txHash' },
        { key: 'partners', rootRef: 'partRef', rootKey: 'partKey', rootHash: 'partHash' },
        { key: 'financeCategories', rootRef: 'catRef', rootKey: 'catKey', rootHash: 'catHash' },
        // Cost projects (nestable) bundling receipts + manual "hand" expenses. Each project:
        // { id, name, parentId|null, note, expenses:[{id, amount, date, note}], created }.
        { key: 'projects', rootRef: 'projRef', rootKey: 'projKey', rootHash: 'projHash' },
    ],
});

// Contacts graduated to a sharded store too (spec §3b) — imported address books grow
// large, so they must stay loss-safe + re-seal only the edited shard. Each contact is
// one shard record (no collections). The record-shard blobs REUSE the existing
// /contacts blob endpoints + contact_blobs ledger that already back avatars (content-
// addressed, so refs never collide). We alias LLModuleStore.contacts to it so every
// cross-module consumer (gallery person-linking, invoices/dashboard reads, bootStore)
// keeps working unchanged — the sharded store exposes the same .data/.newId()/.touch()/
// .load()/.loaded interface as a module store.
window.LLContactsStore = makeShardedStore({ prefix: '/contacts', recordKey: 'contacts', collections: [] });
window.LLModuleStore.contacts = window.LLContactsStore;


// Wait for the vault, then load the sealed gallery index once.
// App-wide confirm modal store (replaces native window.confirm everywhere).
// Usage in Alpine components: `if (! await this.$store.confirm.ask(msg)) return;`
document.addEventListener('alpine:init', () => {
    Alpine.store('confirm', {
        open: false, message: '', _resolve: null,
        isPrompt: false, input: '', placeholder: '', okLabel: '',
        ask(message) {
            this.message = message || ''; this.isPrompt = false; this.okLabel = '';
            this.open = true;
            return new Promise((resolve) => { this._resolve = resolve; });
        },
        // In-app replacement for window.prompt: resolves to the entered string, or
        // null if cancelled. `opts` = { value, placeholder, ok }.
        prompt(message, opts = {}) {
            this.message = message || ''; this.isPrompt = true;
            this.input = opts.value || ''; this.placeholder = opts.placeholder || ''; this.okLabel = opts.ok || '';
            this.open = true;
            return new Promise((resolve) => { this._resolve = resolve; });
        },
        focusPrompt(element) {
            if (this.open && this.isPrompt) Alpine.nextTick(() => element.focus());
        },
        yes() {
            const val = this.isPrompt ? this.input : true;
            this.open = false; const r = this._resolve; this._resolve = null; if (r) r(val);
        },
        no() {
            this.open = false; const r = this._resolve; this._resolve = null;
            if (r) r(this.isPrompt ? null : false);
        },
    });

    // Global navigation/off-canvas state. Drives the mobile hamburger nav drawer
    // and the per-module sidebar slide-over. Opening one closes the other.
    Alpine.store('nav', {
        navOpen: false,
        sidebarOpen: false,
        toggleNav() { this.navOpen = ! this.navOpen; if (this.navOpen) this.sidebarOpen = false; },
        toggleSidebar() { this.sidebarOpen = ! this.sidebarOpen; if (this.sidebarOpen) this.navOpen = false; },
        closeAll() { this.navOpen = false; this.sidebarOpen = false; },
    });

    // Reactive wrapper around the zero-knowledge Vault crypto module. Tracks
    // whether the user's vault is configured (server) and unlocked (this login),
    // so the Files UI can gate on it. All crypto stays in window.Vault; nothing
    // secret is held here.
    Alpine.store('vault', {
        configured: false,
        ready: false, // true once the cached key has been restored (or not) at load
        _unlockedAt: 0, // reactive nonce bumped on lock/unlock so getters re-run
        get unlocked() { this._unlockedAt; return window.Vault.unlocked(); },
        async init() {
            // Restore the cached key (it survives navigation between modules)
            // BEFORE anything reads `unlocked`, and bump the reactive nonce so the
            // getter reflects the restored state — otherwise leaving + returning to
            // Files would wrongly show the vault as locked.
            // Guest and public link pages must never restore or clear account keys.
            if (!document.querySelector('meta[name="vault-owner"]')?.content) { this.ready = true; return; }
            const vault = window.Vault;
            window.addEventListener('storage', (event) => {
                if (event.key === vault.lockEvent || event.key === null) void this.lock(false);
            });
            const check = () => {
                if (vault.expired()) void this.lock();
            };
            window.addEventListener('pageshow', check);
            document.addEventListener('visibilitychange', check);
            // Do not keep idle server sessions alive. Recheck on return and
            // during actual activity. A connectivity failure is not a revocation.
            let checking = false, verified = Date.now();
            const verifyAccess = async () => {
                if (checking || this.locking || document.hidden || !navigator.onLine || !vault.unlocked()) return;
                checking = true;
                verified = Date.now();
                const key = vault.vk;
                let revoked = false;
                try {
                    const status = await vault.status();
                    revoked = !status.configured || status.version !== vault.wrapVersion;
                } catch (error) {
                    revoked = error.status === 401;
                } finally { checking = false; }
                if (revoked && !this.locking && key === vault.vk) {
                    // A revoked session must never flush to another login.
                    this.locking = true;
                    document.documentElement.hidden = true;
                    vault.lock();
                    window.location.reload();
                }
            };
            window.addEventListener('online', verifyAccess);
            window.addEventListener('pageshow', event => { if (event.persisted) void verifyAccess(); });
            document.addEventListener('visibilitychange', verifyAccess);
            let last = 0;
            const onActivity = event => {
                check();
                if (event.isTrusted && !this.locking && !document.hidden && Date.now() - last > 5000) {
                    last = Date.now();
                    if (last - verified > 60000) void verifyAccess();
                    vault.touch();
                }
            };
            for (const event of ['pointerdown', 'keydown', 'wheel', 'touchstart']) {
                window.addEventListener(event, onActivity, { passive: true, capture: true });
            }
            setInterval(check, 2000);
            try { this.configured = (await vault.boot()).configured; } catch { /* stays locked */ }
            this._unlockedAt++;
            this.ready = true;
        },
        async setup(passphrase, remember = false) {
            const code = await window.Vault.setup(passphrase, remember);
            this.configured = true; this._unlockedAt++;
            return code;
        },
        async unlock(passphrase, remember = false) { await window.Vault.unlock(passphrase, remember); this._unlockedAt++; },
        async recover(code, remember = false) { await window.Vault.recover(code, remember); this._unlockedAt++; },
        async changePassphrase(current, replacement, accountPassword) { const code = await window.Vault.changePassphrase(current, replacement, accountPassword); this._unlockedAt++; return code; },
        async setPassphrase(pass, accountPassword) { const code = await window.Vault.setPassphrase(pass, accountPassword); this._unlockedAt++; return code; },
        // Flush any store with a pending debounced save BEFORE the vault key is
        // cleared — otherwise an edit made within the 800ms debounce window right
        // before an idle/manual lock is silently dropped (the lock watcher's reset()
        // cancels the timer, and after lock the VK is gone so it can't be sealed).
        // Only stores with a live timer are flushed, so a lock never causes a
        // spurious PUT.
        async _flushPending() {
            const stores = new Set([...Object.values(window.LLModuleStore),
                window.LLFilesStore, window.LLGalleryStore, window.LLNotesStore,
                window.LLPasswordsStore, window.LLInvoicesStore]);
            await Promise.allSettled([...stores].filter(Boolean).map(s => s._timer ? s.flush() : s._chain));
        },
        async lock(broadcast = true) {
            if (this.locking) return;
            this.locking = true;
            document.documentElement.hidden = true;
            window.Vault.beginLock(broadcast);
            try {
                // A failed network connection must never prevent manual or idle lock.
                await Promise.race([this._flushPending(), new Promise(resolve => setTimeout(resolve, 5000))]);
            } finally {
                window.Vault.lock(false);
                this._unlockedAt++;
                // Drop all component state, including editor buffers, workers and object URLs.
                window.location.reload();
            }
        },
    });
    // Alpine initializes the store automatically. A second boot races with lock.
    Alpine.effect(() => {
        const vault = Alpine.store('vault');
        if (vault.ready) void Alpine.store('privateAvatar').sync(vault.unlocked);
    });
});

// CSP-safe replacement for inline `onsubmit="return confirm(...)"`: any form
// carrying data-confirm asks (via the in-app modal, not window.confirm) before
// submitting. Lets the CSP drop 'unsafe-inline' for scripts.
document.addEventListener('submit', (e) => {
    const form = e.target;
    const message = form?.getAttribute?.('data-confirm');
    if (! message || form.dataset.confirmed) return;
    e.preventDefault();
    Alpine.store('confirm').ask(message).then((ok) => {
        if (ok) { form.dataset.confirmed = '1'; form.submit(); }
    });
}, true);

// Heavy, feature-specific libraries are code-split and loaded on first use so
// they stay out of the initial bundle (pages that never open an editor / export
// a PDF / bulk-download / view a map never download them). Each loader is
// memoised.

/**
 * Live backup run list: loads recent runs as JSON, refreshes after "back up
 * now" (no page reload) and polls while any run is still running. Each finished
 * run can be expanded to its log or downloaded.
 */
Alpine.data('backupRuns', backupRuns);

/**
 * Fire a transient toast. `url` (optional) renders a link inside the toast.
 */
function toast(message, url = null) {
    window.dispatchEvent(new CustomEvent('ll-toast', { detail: { message, url } }));
}
window.llToast = toast;

const pageModules = {
    accountTransfer: () => import('./components/account-transfer'),
    publicLinkHandoff: () => import('./components/public-link-handoff'),
    sharedOwnership: () => import('./components/shared-ownership'),
    vaultGallery: () => import('./components/gallery'),
    vaultFiles: () => import('./components/files'),
    calendar: () => import('./components/calendar'),
    invoices: () => import('./components/invoices'),
    mailArchive: () => import('./components/mail-archive'),
    explore: () => import('./components/explore'),
    passwords: () => import('./components/passwords'),
    contacts: () => import('./components/contacts'),
};
async function loadPageModules() {
    await Promise.all(Object.entries(pageModules).map(async ([name, load]) => {
        const hosts = document.querySelectorAll(`[data-ll-feature="${name}"]`);
        if (!hosts.length) return;
        try {
            Alpine.data(name, (await load()).default);
        } catch {
            for (const host of hosts) {
                // A failed feature chunk should leave the shared shell usable.
                host.setAttribute('x-ignore', '');
                host.hidden = true;
                const notice = document.createElement('p');
                notice.setAttribute('role', 'alert');
                notice.className = 'll-card text-sm';
                notice.textContent = host.dataset.loadError || 'This part of the page could not load. Reload to try again.';
                host.before(notice);
            }
        }
    }));
}

// Component registrations (definitions live in ./components/*).
Alpine.data('toastHub', toastHub);
// Keep notifications above the activity tray, including when it is minimized.
// They retain their own stacking order so dialogs can still cover the tray.
Alpine.directive('toast-offset', (el, _, { cleanup }) => {
    const hub = document.querySelector('[data-toasts]');
    if (!hub) return;
    const observer = new ResizeObserver(() => {
        hub.style.setProperty('--tray-offset', (el.offsetHeight + 8) + 'px');
    });
    observer.observe(el);
    cleanup(() => {
        observer.disconnect();
        hub.style.removeProperty('--tray-offset');
    });
});
Alpine.data('cropModal', cropModal);
Alpine.data('devicePairing', devicePairing);
Alpine.data('pwStrength', pwStrength);
Alpine.data('tagSelect', tagSelect);

Alpine.data('companySettings', companySettings);
Alpine.store('privateAvatar', privateAvatar());
Alpine.data('accountAvatar', accountAvatar);

Alpine.data('notificationBell', notificationBell);
Alpine.data('syncSummary', () => ({
    disconnected: !navigator.onLine,
    sync: Object.create(null),
    get failed() { return Object.values(this.sync).includes('failed'); },
    get pending() { return Object.values(this.sync).includes('pending'); },
    updateSync({ scope, status }) { this.sync[scope] = status; },
}));
Alpine.data('vaultPanel', vaultPanel);

/**
 * Mail archive settings (accounts + sync status only): IMAP account CRUD,
 * "sync now", and a polled status/progress indicator. No message-reading
 * UI yet.
 */

/**
 * File explorer: multiselect, a shared "move to folder" modal (for a single row
 * or the whole selection), inline rename, and a bulk-delete modal.
 *
 * @param {number[]} allIds  Ids of the files currently listed.
 */
/* ---- Zero-knowledge gallery (client-driven) ----
 *
 * The whole library lives in a sealed index (LLGalleryStore); photo bytes +
 * renditions + a per-photo metadata blob are opaque blobs. Nothing is server-
 * readable. On unlock the client processes any un-processed uploads through the
 * transient /gallery/process endpoint (plaintext in, derived out, discarded),
 * re-seals the derived data, and renders the grid from decrypted thumbnails.
 */
/**
 * Public album share viewer (/s/{token}). Runs WITHOUT a vault: the share key
 * comes from the URL fragment and unwraps each blob's per-file key from the
 * sealed manifest. No key or plaintext ever goes to the server.
 */

/**
 * Public file/folder share viewer (/s/{token}). Like publicShare but lists files
 * (a single file or a folder subtree) with preview + download; the share key from
 * the fragment unwraps each blob's per-file key. No key/plaintext hits the server.
 */


/* ---- Zero-knowledge file browser (manifest model) ----
 *
 * The whole directory structure lives in one encrypted manifest; the server
 * stores only that ciphertext and anonymous, padded content blobs. Everything
 * below — listing, search, sort, rename, move, delete — runs on the decrypted
 * manifest in memory and is written back as a whole (optimistic-locked).
 */



/* ---- Zero-knowledge notes (manifest model) ----
 *
 * Whole notes — titles, markdown content, tags, timestamps — live inside one
 * encrypted manifest; the server stores only that ciphertext. Rendering uses
 * GitHub-flavored markdown, sanitised before it touches the DOM.
 */


Alpine.plugin(intersect);

window.Alpine = Alpine;

/**
 * To-do lists + tasks. Zero-knowledge: everything lives in the opaque manifest
 * (one sealed blob shared with notes/bookmarks), so there is no fetch/seal per
 * row — fields (incl. list names + due dates) are plaintext inside the sealed
 * manifest and every mutation edits the in-memory arrays in place then schedules
 * a debounced sealed save. Due dates are sealed too, so there are no server-side
 * reminders — any reminder would only ever be client-side.
 */
/**
 * Shared lifecycle for the per-module zero-knowledge stores (notes, bookmarks,
 * to-dos, …). Each component points local arrays at its own
 * window.LLModuleStore.<module>.data.* once the vault is unlocked, mutates them
 * in place, and schedules a debounced sealed save; on lock it clears those
 * arrays and resets the store. Each component spreads this and supplies its
 * module-specific bits.
 *
 * cfg.store: the module key backing this component (e.g. 'todos').
 * cfg.map: { <store data key>: '<component property>' } — the collections to
 *          wire (e.g. { todos: 'tasks', todoLists: 'lists' }).
 * cfg.onLock(self): optional extra reset (e.g. notes clears currentId).
 */


Alpine.data('todos', todos);

/**
 * Notes: zero-knowledge markdown. Each note's {title, content, tags} is sealed
 * with the per-user vault key; the server only stores/returns ciphertext. The
 * browser decrypts, renders the markdown itself (DOMPurify-sanitised) and re-seals
 * on save. No server render, search or share.
 */
Alpine.data('notes', notes);


/**
 * Contacts. Zero-knowledge: every record lives in the opaque /store manifest
 * (shared with notes/todos) — plaintext inside the sealed blob, so CRUD just
 * edits the in-memory array and schedules a debounced sealed save. The only
 * per-record blob is the optional avatar (kept OUT of the manifest so it stays
 * small): encrypted + uploaded to the contacts blob store, referenced by
 * avatarRef/avatarKey. vCard mapping + gallery-person linking build on this.
 */

Alpine.data('health', health);
Alpine.data('mailKeys', mailKeys);


/**
 * Bookmarks + folders. Zero-knowledge: everything lives in the opaque manifest
 * (one sealed blob shared with notes/todos), so there is no fetch/seal per row —
 * fields are plaintext inside the sealed manifest and every mutation edits the
 * in-memory arrays in place then schedules a debounced sealed save.
 */
Alpine.data('bookmarks', bookmarks);

/**
 * Mail signatures management page: list + rich-text editor for reusable HTML
 * signatures (unlimited, one default).
 */

/**
 * Mail identities management page: all identities grouped by account, each
 * editable with an optional linked signature. At least one identity per account.
 */

/**
 * Dedicated mail account settings page (add/edit). Clean sectioned form with an
 * IMAP + SMTP connection test; identities and signatures are managed on their
 * own pages (linked from here). Replaces the cramped account modal.
 */

/**
 * Password manager ("passwords"). Zero-knowledge like the other opaque-store
 * modules: every secret lives as a record in the sealed passwords store
 * (LLPasswordsStore.data.secrets), unlocked with the vault key. Six item types (login, password,
 * card, wifi, license, server); per-item version history on every field change;
 * client-side TOTP, password generator, Wi-Fi QR, and copy-with-auto-clear.
 */
Alpine.data('dashboard', dashboard);

/**
 * Explore: zero-knowledge map. Tracks, photo↔track couplings and coupling
 * tolerances live in the sealed `explore` module store; gallery photos are read
 * from the decrypted gallery index. Leaflet (OSM raster tiles in the browser),
 * uPlot (elevation) and fflate (KMZ unzip) are all lazy-loaded on demand.
 */

Alpine.plugin(dialog);
void loadPageModules().then(() => Alpine.start());

// PWA: register the service worker (network-first navigations with an offline
// fallback; hashed build assets cached). Registration failures are non-fatal.
// Skip on public visitor pages (upload/download/share links) — they must not be
// handled by the app's PWA shell.
if ('serviceWorker' in navigator && ! /^\/(u|f|p)\//.test(location.pathname)) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
}

// Theme "system": follow OS scheme changes live (the head bootstrap only ran
// at load). Explicit light/dark settings ignore the OS.
matchMedia('(prefers-color-scheme: dark)').addEventListener('change', (e) => {
    if (document.documentElement.dataset.theme === 'system') {
        document.documentElement.classList.toggle('dark', e.matches);
    }
});
