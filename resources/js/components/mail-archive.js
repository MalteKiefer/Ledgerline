import { galleryReconcile } from '../shared/gallery-reconcile';
// Mail archive LIST view. Zero-knowledge: the server lists only the
// metadata ledger (id / account / folder / size / archived-at / sealed_key).
// This component pulls the WHOLE ledger for the current account scope, decrypts
// each blob with the vault identity secret, and parses just the envelope
// (From / To / Subject / Date / has-attachment) CLIENT-side. All filtering,
// sorting and pagination then happen locally over that decrypted cache — the
// server never sees sender/subject/etc, so it cannot filter on them for us.

import { getJson, postForm } from '../shared/api.js';
import { fetchBlobBuffer } from '../shared/blob-io.js';
import { parseMessage, parseDate, displayAddress, splitMessage, isSpam, parseAuthResults, rawHeaderBlock } from '../shared/mime.js';
import { formatDate, saveBlobAs } from '../shared/dom.js';
import { mailFrame, privateHtml } from '../shared/private-html.js';
import { discardLegacyMailCache } from '../shared/mail-cache.js';
import { sealEml, sealForOwner } from '../shared/mail-import.js';
import { isPgpEncrypted, extractPgpMessage, decrypt as pgpDecrypt } from '../shared/pgp.js';
import { isSmimeEncrypted, decryptSmime } from '../shared/smime.js';
import { padBlob } from '../shared/padme.js';
import { fileSig } from '../shared/file-sig.js';

// Remove the previous plaintext cache on app startup even if Mail is not opened.
discardLegacyMailCache();

const DECRYPT_CONCURRENCY = 8;

// Base64-encode a Uint8Array without blowing the call stack on large messages.
function bytesToB64(bytes) {
    let bin = '';
    const chunk = 0x8000;
    for (let i = 0; i < bytes.length; i += chunk) {
        bin += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
    }
    return btoa(bin);
}

function b64ToBytes(b64) {
    const bin = atob(b64);
    const out = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
}
// Only one range of the encrypted ledger is held in memory at a time.
// Browser search is limited to this unlocked range.
const MAX_LOAD = 50000;
const LEDGER_PAGE = 1000;

export default (config) => ({
    config,
    cache: [],       // all decrypted rows for the current account scope
    accounts: [],    // [{id, name}] for the mailbox filter
    loading: false,
    _generation: 0,
    _pendingRows: null,
    progress: 0,
    progressTotal: 0,
    ledgerWindow: 0,
    ledgerStarts: [null],
    nextLedgerCursor: null,
    error: '',
    showTrash: false,
    selected: [],
    importing: false,
    importResult: '',
    failedFiles: [], pendingFiles: [],
    // filters
    fAccount: '',
    fFolder: 'INBOX', // default the archive view to the INBOX folder
    fText: '',
    fFrom: '',
    fTo: '',
    searchBody: true,      // include the message body in text search
    _savingAtt: false,     // an attachment save (to Files/Gallery) is in progress
    reindexing: false,     // full-text (content) reindex in progress
    reindexDone: 0,
    reindexTotal: 0,
    // pagination (client-side, over filtered)
    page: 1,
    perPage: 50,

    get unlocked() {
        return this.$store.vault?.unlocked === true;
    },

    async init() {
        this.$watch(() => this.unlocked, (v) => {
            if (v) { this.load(); return; }
            this._generation++;
            this._pendingRows?.clear();
            this._pendingRows = null;
            this.loading = this.importing = this.reindexing = false;
            this.progress = this.progressTotal = this.reindexDone = this.reindexTotal = 0;
            this.fAccount = '';
            this.closeMessage();
            this.cache = [];
            this.accounts = [];
            this.ledgerWindow = 0;
            this.ledgerStarts = [null];
            this.nextLedgerCursor = null;
            window.LLModuleStore.mailstate.reset();
            window.LLModuleStore.mailkeys?.reset();
            this.importResult = '';
            this.failedFiles = []; this.pendingFiles = [];
            this.selected = [];
            this.fText = this.fFrom = this.fTo = '';
            this.fFolder = 'INBOX';
        });
        this.$watch(() => this.fAccount, () => this.resetLedgerScope());
        this.$watch(() => this.showTrash, () => this.resetLedgerScope());
        for (const k of ['fFolder', 'fText', 'fFrom', 'fTo']) this.$watch(() => this[k], () => { this.page = 1; });
        if (this.unlocked) this.load();
    },

    resetLedgerScope() {
        this._generation++;
        this._pendingRows?.clear();
        this._pendingRows = null;
        this.loading = false;
        this.closeMessage();
        this.cache = [];
        this.selected = [];
        this.ledgerWindow = 0;
        this.ledgerStarts = [null];
        this.nextLedgerCursor = null;
        return this.load();
    },

    async load(windowIndex = this.ledgerWindow, start = this.ledgerStarts[windowIndex]) {
        if (!this.unlocked || this.loading) return;
        this.loading = true;
        const generation = this._generation;
        const active = () => this.unlocked && this._generation === generation;
        const state = window.LLModuleStore.mailstate;
        this.error = '';
        this.progress = 0;
        this.progressTotal = 0;
        try {
            if (!state.loaded) await state.load();
            else await state.refresh();
            if (!active()) return;
            if (!Array.isArray(state.data.read)) throw new Error('Invalid mail state');
            const { rows: ledger, next } = await this.fetchLedger(generation, start);
            if (!active()) return;
            if (!this.fAccount) {
                const previousAccounts = this.accounts.map(account => account.id);
                this.accounts = [...new Set([...previousAccounts, ...ledger.map(m => m.account_id).filter(Boolean)])]
                    .map(id => ({ id, name: '#' + id }));
            }

            // Warm the identity-key cache ONCE up front. Every decryptMailBlob
            // needs it; without pre-warming, the concurrent decrypt pool would
            // each call ensureIdentityKeys and — if the very first GET /vaults/keys
            // hits the rate limit — spiral into a 429 storm (no cache to short-
            // circuit the retries). One awaited call fills Vault._idKeys so the
            // 8000 decrypts below all hit the in-memory cache, zero extra fetches.
            if (window.Vault?.unlocked) {
                try { await window.Vault.ensureIdentityKeys(); } catch { /* locked / transient — decrypts will surface it */ }
            }

            // Decrypted search data lives only in this unlocked view.
            if (!active()) return;
            const cached = new Map();
            this._pendingRows = cached;
            const needEnv = [];
            const needBackfill = [];
            for (const m of ledger) {
                if (m.envelope && m.envelope_key) needEnv.push(m);
                else needBackfill.push(m);
            }
            this.progressTotal = needEnv.length + needBackfill.length;

            await this._pool(needEnv, DECRYPT_CONCURRENCY, async (m) => {
                try { const e = await this._decryptEnvelope(m); if (active()) cached.set(m.id, e); } catch { /* skip */ }
                if (active()) this.progress++;
            });
            if (!active()) return;
            await this._pool(needBackfill, 4, async (m) => {
                try { const e = await this._backfill(m); if (active()) cached.set(m.id, e); } catch { /* skip */ }
                if (active()) this.progress++;
            });
            if (!active()) return;
            const read = new Set(state.data.read.map(r => r.id));
            this.cache = ledger.map(m => this._buildRow(m, cached.get(m.id), read.has(m.id)));
            this.ledgerWindow = windowIndex;
            this.ledgerStarts[windowIndex] = start ?? null;
            this.nextLedgerCursor = next;
            this.closeMessage();
            // Default-to-INBOX only holds if the mailbox actually has an INBOX
            // folder; otherwise fall back to "all folders" so nothing is hidden.
            if (this.fFolder === 'INBOX' && !this.cache.some((r) => r.folder === 'INBOX')) this.fFolder = '';
            this.page = 1;
            this.selected = [];
        } catch (e) {
            if (active()) this.error = this.config.loadFailed;
        } finally {
            if (generation === this._generation) {
                this._pendingRows = null;
                this.loading = false;
            }
        }
    },

    async importMail(input) {
        if (this.importing || !this.unlocked || !input.files?.length) return;
        const generation = this._generation;
        const active = () => this.unlocked && this._generation === generation;
        const files = Array.from(input.files);
        input.value = '';
        this.importing = true;
        this.importResult = '';
        this.progress = 0;
        this.progressTotal = files.length;
        this.failedFiles = []; this.pendingFiles = [];
        let added = 0, duplicates = 0;
        try {
            for (const file of files) {
                if (!active()) break;
                let accepted = false;
                try {
                    const body = await sealEml(file, window.Vault);
                    if (!active()) break;
                    const send = () => fetch(this.config.importUrl, {
                        method: 'POST', body, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.config.csrf },
                    });
                    let res = await send();
                    if (res.status === 429) {
                        // A large import can cross the per-minute limit. Retry the
                        // same ciphertext once after the server's throttle window.
                        const delay = Math.min(60, Math.max(1, Number(res.headers.get('Retry-After')) || 60));
                        await new Promise((resolve) => setTimeout(resolve, (delay + 1) * 1000));
                        if (!active()) break;
                        res = await send();
                    }
                    if ([401, 403, 419, 429].includes(res.status)) break;
                    if (!res.ok) continue;
                    const result = await res.json();
                    if (result.duplicate === true) duplicates++;
                    else if (result.id) added++;
                    accepted = result.duplicate === true || !!result.id;
                } catch { /* Count this failure and continue with the other files. */ }
                finally {
                    if (active()) {
                        if (!accepted) this.failedFiles.push(file);
                        this.progress++;
                    }
                }
            }
        } finally {
            if (active()) {
                this.importing = false;
                this.pendingFiles = files.slice(this.progress);
                this.importResult = this.config.importSummary.replace(':added', added).replace(':duplicates', duplicates)
                    .replace(':failed', this.failedFiles.length).replace(':pending', this.pendingFiles.length);
            }
        }
        if (added && active()) {
            this.fText = this.fFrom = this.fTo = '';
            this.fFolder = 'INBOX';
            this.fAccount = '';
            this.showTrash = false;
            await this.load();
        }
    },

    accountName(id) {
        return this.accounts.find((a) => a.id === id)?.name || (id ? `#${id}` : this.config.unknown);
    },

    olderLedger() {
        if (this.nextLedgerCursor) return this.load(this.ledgerWindow + 1, this.nextLedgerCursor);
    },

    newerLedger() {
        if (this.ledgerWindow > 0) return this.load(this.ledgerWindow - 1);
    },

    async fetchLedger(generation, start = null) {
        const rows = [];
        const params = new URLSearchParams({ cursor_paging: '1', per_page: String(LEDGER_PAGE) });
        if (this.fAccount) params.set('account_id', this.fAccount);
        if (this.showTrash) params.set('trashed', '1');
        let cursor = start;
        do {
            if (cursor) params.set('cursor', cursor);
            const res = await getJson(`${this.config.messagesUrl}?${params}`);
            if (!this.unlocked || generation !== this._generation) return { rows: [], next: null };
            if (!Array.isArray(res.data)) throw new Error('Invalid mail ledger');
            rows.push(...res.data);
            const next = res.meta?.next_cursor ?? null;
            if (next && (typeof next !== 'string' || next === cursor || !res.data.length)) throw new Error('Invalid mail cursor');
            cursor = next;
        } while (cursor && rows.length < MAX_LOAD);
        return { rows, next: cursor };
    },

    // Bounded-concurrency runner.
    async _pool(items, conc, fn) {
        let i = 0;
        const generation = this._generation;
        const worker = async () => {
            while (i < items.length && this.unlocked && generation === this._generation) await fn(items[i++]);
        };
        await Promise.all(Array.from({ length: Math.max(1, Math.min(conc, items.length)) }, worker));
    },

    // Build a cached envelope object from a parsed RFC822 envelope.
    _envFromParsed(m, e) {
        const d = parseDate(e.date);
        const iso = d ? d.toISOString() : m.created_at;
        return {
            id: m.id,
            from: displayAddress(e.from) || this.config.unknown,
            fromRaw: e.from || '',
            to: displayAddress(e.to) || this.config.unknown,
            subject: e.subject || this.config.noSubject,
            date: iso,
            ts: d ? d.getTime() : (Date.parse(m.created_at) || 0),
            hasAttachment: e.hasAttachment === true,
            spam: e.spam === true,
        };
    },

    // Decrypt a server-stored (tiny) envelope blob.
    async _decryptEnvelope(m) {
        const buffer = b64ToBytes(m.envelope);
        const bytes = await window.Vault.decryptMailBlob(m.envelope_key, buffer);
        const obj = JSON.parse(new TextDecoder().decode(bytes));
        obj.id = m.id;
        return obj;
    },

    // A searchable plaintext of the message body, for full-text (content) search.
    // Prefers text/plain; strips HTML to text otherwise. Normalised (collapsed
    // whitespace, lower-cased) and capped so the sealed envelope stays bounded.
    _bodyIndex(msg) {
        let t = msg.textBody || '';
        if (!t && msg.htmlBody) t = msg.htmlBody.replace(/<[^>]+>/g, ' ');
        // include attachment filenames in the index too
        const names = (msg.attachments || []).map((a) => a.filename || '').join(' ');
        return `${t} ${names}`.replace(/\s+/g, ' ').trim().slice(0, 20000).toLowerCase();
    },

    // No envelope yet: decrypt the full body ONCE, build the envelope (incl. the
    // searchable body index), and upload it (sealed to our own keys) so future
    // loads / other devices skip the body.
    async _backfill(m) {
        const generation = this._generation;
        const buffer = await fetchBlobBuffer(this.config.rawBase.replace('__id__', m.id));
        const bytes = await window.Vault.decryptMailBlob(m.sealed_key, buffer);
        if (!this.unlocked || generation !== this._generation) return;
        const msg = parseMessage(bytes);
        const env = this._envFromParsed(m, msg.envelope);
        env.body = this._bodyIndex(msg);
        this._uploadEnvelope(m.id, env).catch(() => {});
        return env;
    },

    async _uploadEnvelope(id, env) {
        const json = new TextEncoder().encode(JSON.stringify(env));
        const sealed = await sealForOwner(json, window.Vault);
        await postForm(this.config.envelopeBase.replace('__id__', id), {
            envelope: bytesToB64(sealed.blob),
            envelope_key: sealed.sealedKey,
        });
    },

    // How many loaded messages have no body index yet (envelope built before
    // content search existed). Content search only matches indexed messages.
    get unindexedCount() {
        return this.cache.filter((r) => r.ok && !r.hasBody).length;
    },

    // Build the full-text body index for every message that lacks one: decrypt
    // the blob once, extract the searchable body, re-seal the envelope (with the
    // body) and cache it. Bounded concurrency + progress; safe to re-run.
    async reindexContent() {
        if (this.reindexing || !this.unlocked) return;
        const generation = this._generation;
        const todo = this.cache.filter((r) => r.ok && !r.hasBody);
        if (!todo.length) return;
        this.reindexing = true;
        this.reindexDone = 0;
        this.reindexTotal = todo.length;
        let count = 0;
        await this._pool(todo, 4, async (r) => {
            try {
                const buffer = await fetchBlobBuffer(this.config.rawBase.replace('__id__', r.id));
                const bytes = await window.Vault.decryptMailBlob(r.sealedKey, buffer);
                const msg = parseMessage(bytes);
                const env = this._envFromParsed({ id: r.id, created_at: r.archivedAt }, msg.envelope);
                env.body = this._bodyIndex(msg);
                await this._uploadEnvelope(r.id, env).catch(() => {});
                if (!this.unlocked || generation !== this._generation) return;
                count++;
                // live-update the row so search works immediately
                r.body = env.body; r.hasBody = true;
            } catch { /* skip one */ }
            if (generation === this._generation) this.reindexDone++;
        });
        if (generation !== this._generation) return;
        this.reindexing = false;
        window.llToast?.(this.config.reindexDoneMsg.replace(':n', String(count)));
    },

    // Only the decrypted state store determines whether a message has been read.
    _buildRow(m, env, seen = false) {
        const base = {
            id: m.id,
            sealedKey: m.sealed_key,
            folder: m.folder,
            accountId: m.account_id,
            mailbox: this.accountName(m.account_id),
            archivedAt: m.created_at,
            seen,
            trashed: m.trashed === true,
        };
        if (!env) {
            return { ...base, from: '', fromRaw: '', to: '', subject: this.config.decryptFailed, date: base.archivedAt, ts: Date.parse(base.archivedAt) || 0, dateLabel: formatDate(base.archivedAt), hasAttachment: false, ok: false };
        }
        return {
            ...base,
            from: env.from,
            fromRaw: env.fromRaw,
            to: env.to,
            subject: env.subject,
            date: env.date,
            ts: env.ts,
            dateLabel: formatDate(env.date, { dateStyle: 'medium', timeStyle: 'short' }),
            hasAttachment: env.hasAttachment,
            spam: env.spam === true,
            body: env.body || '',          // searchable body index ('' if not indexed yet)
            hasBody: typeof env.body === 'string',
            ok: true,
        };
    },

    get folders() {
        return [...new Set(this.cache.map((r) => r.folder))].sort();
    },

    // Unread count in the (non-trash) archive — shown in the tab/list header.
    get unreadCount() {
        return this.cache.filter((r) => !r.seen && !r.trashed).length;
    },

    // ---- Read / unread ----
    // ID-keyed records let the module store merge independent edits across devices.
    async setSeen(ids, seen) {
        if (!ids.length || !this.unlocked) return;
        const state = window.LLModuleStore.mailstate;
        if (!state.loaded) return;
        const generation = this._generation;
        const before = state.data.read;
        const read = new Set(before.map(r => r.id));
        for (const id of ids) {
            if (seen) read.add(id);
            else read.delete(id);
        }
        const next = Array.from(read, id => ({ id }));
        state.data.read = next;
        this._applyRead(read);
        const saved = await state.flush();
        if (!this.unlocked || this._generation !== generation || !state.loaded) return;
        if (!saved) {
            if (state.data.read === next) state.data.read = before;
            window.llToast?.(this.config.seenFailed);
        }
        // A 409 may have merged additional changes from another device.
        this._applyRead(new Set(state.data.read.map(r => r.id)));
    },
    _applyRead(read) {
        for (const row of this.cache) row.seen = read.has(row.id);
        if (this.open) this.open.seen = read.has(this.open.id);
    },
    async bulkMarkSeen(seen) {
        if (!this.selected.length) return;
        await this.setSeen([...this.selected], seen);
        this.selected = [];
    },

    get filtered() {
        const q = this.fText.trim().toLowerCase();
        const fromTs = this.fFrom ? Date.parse(this.fFrom) : null;
        const toTs = this.fTo ? Date.parse(this.fTo) + 86_400_000 : null; // inclusive end-of-day
        return this.cache.filter((r) => {
            // The trash is a SINGLE bin across all folders — never filter it by
            // folder (the folder filter only applies to the archive view).
            if (!this.showTrash && this.fFolder && r.folder !== this.fFolder) return false;
            if (q) {
                // Header fields always; body index too when content-search is on.
                const hay = `${r.from} ${r.fromRaw} ${r.to} ${r.subject}`.toLowerCase()
                    + (this.searchBody ? ' ' + (r.body || '') : '');
                if (!hay.includes(q)) return false;
            }
            if (fromTs !== null && r.ts < fromTs) return false;
            if (toTs !== null && r.ts >= toTs) return false;
            return true;
        }).sort((a, b) => b.ts - a.ts);
    },

    get lastPage() {
        return Math.max(1, Math.ceil(this.filtered.length / this.perPage));
    },

    get pageRows() {
        const start = (this.page - 1) * this.perPage;
        return this.filtered.slice(start, start + this.perPage);
    },

    get filtersActive() {
        return this.fFolder !== '' || this.fText !== '' || this.fFrom !== '' || this.fTo !== '';
    },

    resetFilters() {
        this.fFolder = ''; this.fText = ''; this.fFrom = ''; this.fTo = '';
        this.page = 1;
    },

    goto(p) {
        if (p < 1 || p > this.lastPage || p === this.page) return;
        this.page = p;
        window.scrollTo({ top: 0, behavior: 'smooth' });
    },

    // ---- message / attachments modal ------------------------------------
    open: null,        // the row being viewed
    openLoading: false,
    openError: '',
    msg: null,         // { textBody, htmlBody, attachments }
    pgp: '',           // '' | 'ok' | 'nokey' | 'fail' — decryption status
    spam: false,
    auth: {},          // { spf, dkim, dmarc }
    rawHead: '',
    showHeaders: false,
    bodyFrame: '',     // srcdoc for the sandboxed iframe
    _raw: null,        // decrypted RFC822 bytes of the open message (for EML export)
    _urls: [],         // object URLs to revoke on close

    get bodyText() {
        if (!this.msg) return '';
        return this.msg.textBody || '';
    },

    async openMessage(r) {
        this.open = r;
        const generation = this._generation;
        this.msg = null;
        this.pgp = '';
        this.spam = false;
        this.auth = {};
        this.rawHead = '';
        this.showHeaders = false;
        this.bodyFrame = '';
        this._raw = null;
        this.openError = '';
        this.openLoading = true;
        try {
            const buffer = await fetchBlobBuffer(this.config.rawBase.replace('__id__', r.id));
            const bytes = await window.Vault.decryptMailBlob(r.sealedKey, buffer);
            if (!this.unlocked || generation !== this._generation || this.open?.id !== r.id) return;
            this._raw = bytes; // ORIGINAL bytes (kept intact for EML export)
            let message = parseMessage(bytes);

            // Spam flag + SPF/DKIM/DMARC + raw headers come from the ORIGINAL
            // (outer) headers of the received mail.
            const outer = splitMessage(bytes).headers;
            this.spam = isSpam(outer);
            this.auth = parseAuthResults(outer);
            this.rawHead = rawHeaderBlock(bytes);
            this.showHeaders = false;

            // PGP: if the body is encrypted (inline or PGP/MIME), decrypt it with
            // the vault-sealed private keys and re-parse the plaintext. Headers
            // (from/to/subject) are on the outer message and stay as-is.
            this.pgp = '';
            let pgp = '';
            const rawText = new TextDecoder('latin1').decode(bytes);
            if (isPgpEncrypted(rawText)) {
                const armored = extractPgpMessage(rawText);
                const keys = await this._pgpKeys();
                if (!keys.length) {
                    pgp = 'nokey';
                } else if (armored) {
                    try {
                        const { text } = await pgpDecrypt(armored, keys);
                        message = parseMessage(text);
                        pgp = 'ok';
                    } catch { pgp = 'fail'; }
                }
            } else if (isSmimeEncrypted(rawText)) {
                const keys = await this._smimeKeys();
                if (!keys.length) {
                    pgp = 'nokey';
                } else {
                    try {
                        const { text } = await decryptSmime(rawText, keys);
                        message = parseMessage(text);
                        pgp = 'ok';
                    } catch { pgp = 'fail'; }
                }
            }

            const frame = await this._renderBody(message);
            if (!this.unlocked || generation !== this._generation || this.open?.id !== r.id) return;
            this.pgp = pgp;
            this.msg = message;
            this.bodyFrame = frame;
            if (!r.seen) void this.setSeen([r.id], true);
        } catch {
            if (generation === this._generation && this.open?.id === r.id) this.openError = this.config.decryptFailed;
        } finally {
            if (generation === this._generation && this.open?.id === r.id) this.openLoading = false;
        }
    },

    // Attachments shown in the list — inline (cid) images are embedded into the
    // body instead, so they are hidden from the download list.
    get realAttachments() {
        return (this.msg?.attachments || []).filter((a) => !a.inline);
    },

    // Resolve inline cid: image references to data: URIs from the message's own
    // (already decrypted) attachment bytes. These are embedded images (signatures,
    // logos) — NOT remote content — so they render under any CSP via data:.
    _resolveCidImages(html, attachments) {
        if (!html || !/cid:/i.test(html)) return html;
        const map = new Map();
        for (const a of (attachments || [])) {
            if (a.contentId) map.set(a.contentId.toLowerCase(), a);
        }
        if (map.size === 0) return html;
        return html.replace(/src\s*=\s*(["'])cid:([^"']+)\1/gi, (m, q, id) => {
            const key = id.trim().toLowerCase().replace(/^<|>$/g, '');
            const att = map.get(key);
            if (!att?.bytes || !/^image\/(?:png|jpeg|gif|webp|avif)$/i.test(att.contentType)) return m;
            return `src=${q}data:${att.contentType};base64,${bytesToB64(att.bytes)}${q}`;
        });
    },

    async _renderBody(message) {
        if (!message.htmlBody) return '';
        const purifier = (await import('dompurify')).default;
        const html = this._resolveCidImages(message.htmlBody, message.attachments);
        const clean = privateHtml(purifier, html);
        return clean ? mailFrame(clean) : '';
    },

    // Vault-sealed PGP private keys for decryption ([] if none / locked).
    async _pgpKeys() {
        return (await this._mailKeys())
            .filter((k) => k.type !== 'smime' && k.privateKey)
            .map((k) => ({ privateKey: k.privateKey, passphrase: k.passphrase }));
    },

    async _smimeKeys() {
        return (await this._mailKeys())
            .filter((k) => k.type === 'smime' && k.privateKeyPem && k.certPem)
            .map((k) => ({ privateKeyPem: k.privateKeyPem, certPem: k.certPem }));
    },

    async _mailKeys() {
        const st = window.LLModuleStore?.mailkeys;
        if (!st) return [];
        try { await st.load(); return st.data.keys || []; } catch { return []; }
    },

    closeMessage() {
        for (const u of this._urls) URL.revokeObjectURL(u);
        this._urls = [];
        this.open = null;
        this.bodyFrame = this.rawHead = this.pgp = this.openError = '';
        this.openLoading = this.spam = this.showHeaders = false;
        this.auth = {};
        this.msg = null;
        this._raw = null;
    },

    exportEml() {
        if (!this.unlocked || !this._raw) return;
        saveBlobAs(new Blob([this._raw], { type: 'message/rfc822' }), this.open.id + '.eml');
    },

    // Soft-hide (trash) or restore messages by id — immutable, never a hard
    // delete. `ids` defaults to the open message.
    async trashIds(ids) {
        if (!ids.length) return;
        try {
            await postForm(this.config.trashBase, { ids });
            this.cache = this.cache.filter((r) => !ids.includes(r.id));
            window.llToast?.(this.config.trashDone.replace(':n', String(ids.length)));
        } catch {
            window.llToast?.(this.config.trashFailed);
        }
    },

    async restoreIds(ids) {
        if (!ids.length) return;
        try {
            await postForm(this.config.restoreBase, { ids });
            this.cache = this.cache.filter((r) => !ids.includes(r.id));
            window.llToast?.(this.config.restoreDone.replace(':n', String(ids.length)));
        } catch {
            window.llToast?.(this.config.trashFailed);
        }
    },

    async trashOpen() {
        if (!this.open) return;
        if (!await this.$store.confirm.ask(this.config.trashConfirm)) return;
        const id = this.open.id;
        this.closeMessage();
        await this.trashIds([id]);
    },

    async restoreOpen() {
        if (!this.open) return;
        const id = this.open.id;
        this.closeMessage();
        await this.restoreIds([id]);
    },

    // ---- multi-select ----------------------------------------------------
    isSelected(id) { return this.selected.includes(id); },
    toggleSelect(id) {
        const i = this.selected.indexOf(id);
        if (i >= 0) this.selected.splice(i, 1); else this.selected.push(id);
    },
    get selectedCount() { return this.selected.length; },
    get pageIds() { return this.pageRows.map((r) => r.id); },
    get allPageSelected() {
        const ids = this.pageIds;
        return ids.length > 0 && ids.every((id) => this.selected.includes(id));
    },
    toggleSelectAllPage() {
        const ids = this.pageIds;
        if (this.allPageSelected) {
            this.selected = this.selected.filter((id) => !ids.includes(id));
        } else {
            for (const id of ids) if (!this.selected.includes(id)) this.selected.push(id);
        }
    },
    clearSelection() { this.selected = []; },

    async bulkTrash() {
        if (!this.selected.length) return;
        if (!await this.$store.confirm.ask(this.config.trashConfirm)) return;
        await this.trashIds([...this.selected]);
        this.selected = [];
    },
    async bulkRestore() {
        if (!this.selected.length) return;
        await this.restoreIds([...this.selected]);
        this.selected = [];
    },
    // Only these types are ever rendered INLINE (same-origin blob URL). Mail
    // attachments are fully attacker-controlled, so opening e.g. text/html or
    // image/svg+xml inline would execute script on the app origin (XSS).
    // Everything else falls back to a download (saveBlobAs never executes).
    // SVG is deliberately excluded (it can carry script); PDFs render in the
    // browser's own sandboxed viewer.
    _viewable(att) {
        return ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf', 'text/plain']
            .includes((att.contentType || '').toLowerCase());
    },

    canView(att) {
        return this._viewable(att);
    },

    viewAttachment(att) {
        if (!this._viewable(att)) { this.downloadAttachment(att); return; }
        const url = URL.createObjectURL(new Blob([att.bytes], { type: att.contentType }));
        this._urls.push(url);
        window.open(url, '_blank', 'noopener');
    },

    downloadAttachment(att) {
        // application/octet-stream forces a save, never an inline render.
        saveBlobAs(new Blob([att.bytes], { type: 'application/octet-stream' }), att.filename);
    },

    // ---- Save an attachment into another module ----

    // Save an attachment into the personal Files store (zero-knowledge: encrypt in
    // the browser under the personal VK, upload only ciphertext, register the file
    // record at the Files root). Reuses the exact upload contract of the Files
    // module (/files/upload → {id}; padded ciphertext blob). A full reconcile with
    // the COMPLETE live-set follows so the fresh blob is protected from the orphan
    // sweep (a partial reconcile would delete other blobs — never send one).
    async saveAttachmentToFiles(att) {
        if (this._savingAtt) return;
        this._savingAtt = true;
        try {
            if (!window.Vault?.unlocked) { this.unlock(); return; }
            if (!window.LLFilesStore.loaded) await window.LLFilesStore.load();
            if (window.LLFilesStore.degraded) { window.llToast?.(this.config.saveFailed); return; }

            const bytes = att.bytes instanceof Uint8Array ? att.bytes : new Uint8Array(att.bytes);
            const name = att.filename || 'attachment';
            const mime = att.contentType || 'application/octet-stream';
            const enc = window.Vault.encryptContent(bytes, { name, mime });
            const cipher = new File([await padBlob(enc.blob)], 'blob.enc', { type: 'application/octet-stream' });
            const id = await this._uploadFileBlob(cipher);

            window.LLFilesStore.data.files.push({
                id: crypto.randomUUID(),
                blob: id,
                encFileKey: enc.encFileKey,
                name,
                mime,
                size: bytes.length,
                folder: null, // root
                created: new Date().toISOString(),
                versions: [],
            });
            await window.LLFilesStore.flush();      // durable sealed save
            await this._reconcileFiles();           // protect the fresh blob
            window.llToast?.(this.config.savedToFiles);
        } catch {
            window.llToast?.(this.config.saveFailed);
        } finally {
            this._savingAtt = false;
        }
    },

    _uploadFileBlob(cipherFile) {
        const fd = new FormData();
        fd.append('_token', this.config.csrf);
        fd.append('file', cipherFile, cipherFile.name);
        return fetch(this.config.filesUploadUrl, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
        }).then((res) => {
            if (!res.ok) throw new Error('upload failed');
            return res.json();
        }).then((j) => j.id);
    },

    // Whether the "save to Gallery" action applies (image or video attachment).
    canGallery(att) {
        const t = (att.contentType || '').toLowerCase();
        return t.startsWith('image/') || t.startsWith('video/');
    },

    // Save an image/video attachment into the Gallery (zero-knowledge): encrypt
    // the original under the personal VK, upload the ciphertext to /gallery/upload,
    // register a photo record. Thumbnails/medium + ML are derived by the Gallery's
    // own pipeline the next time it opens (the record has no thumbRef → pending),
    // exactly as a deferred (HEIC/video) upload would. A full reconcile protects
    // the fresh blob from the orphan sweep.
    async saveAttachmentToGallery(att) {
        if (this._savingAtt) return;
        this._savingAtt = true;
        try {
            if (!window.Vault?.unlocked) { this.unlock(); return; }
            if (!window.LLGalleryStore.loaded) await window.LLGalleryStore.load();
            if (window.LLGalleryStore.degraded) { window.llToast?.(this.config.saveFailed); return; }

            const bytes = att.bytes instanceof Uint8Array ? att.bytes : new Uint8Array(att.bytes);
            const name = att.filename || 'attachment';
            const mime = att.contentType || 'application/octet-stream';
            const sig = await fileSig(bytes).catch(() => null);
            // Skip if this exact content is already in the library.
            if (sig && window.LLGalleryStore.data.photos.some((p) => p.sig === sig)) {
                window.llToast?.(this.config.savedToGallery);
                return;
            }
            const enc = window.Vault.encryptContent(bytes, { name, mime });
            const cipher = new File([await padBlob(enc.blob)], 'blob.enc', { type: 'application/octet-stream' });
            const id = await this._uploadGalleryBlob(cipher);

            window.LLGalleryStore.data.photos.unshift({
                id: window.LLGalleryStore.newId(),
                originalRef: id,
                originalKey: enc.encFileKey,
                name,
                mime,
                size: bytes.length,
                media_type: mime.toLowerCase().startsWith('video/') ? 'video' : 'image',
                sig,
                created: new Date().toISOString(),
            });
            await window.LLGalleryStore.flush();
            await this._reconcileGallery();
            window.llToast?.(this.config.savedToGallery);
        } catch {
            window.llToast?.(this.config.saveFailed);
        } finally {
            this._savingAtt = false;
        }
    },

    _uploadGalleryBlob(cipherFile) {
        const fd = new FormData();
        fd.append('_token', this.config.csrf);
        fd.append('file', cipherFile, cipherFile.name);
        return fetch(this.config.galleryUploadUrl, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: fd,
        }).then((res) => {
            if (!res.ok) throw new Error('upload failed');
            return res.json();
        }).then((j) => j.id);
    },

    // Full Gallery live-set (every photo's blob refs + shard refs) so the fresh
    // blob survives the orphan sweep. Mirrors gallery.js reconcileBlobs.
    async _reconcileGallery() {
        const payload = galleryReconcile(window.LLGalleryStore);
        if (!payload || payload.blobs.length > 100000) return;
        try {
            await fetch(this.config.galleryReconcileUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': this.config.csrf },
                body: JSON.stringify(payload),
            });
        } catch { /* best effort */ }
    },

    // Report the FULL Files live-set (every file blob + text/emb/version refs +
    // the sealed-store shard refs) so the orphan sweep keeps the just-added blob.
    // Mirrors files.js _reconcileNow — the set MUST be complete or referenced
    // blobs would be reclaimed.
    async _reconcileFiles() {
        const blobs = [];
        for (const f of window.LLFilesStore.data.files) {
            if (f.blob) blobs.push(f.blob);
            if (f.textRef) blobs.push(f.textRef);
            if (f.embRef) blobs.push(f.embRef);
            for (const v of f.versions ?? []) if (v.blob) blobs.push(v.blob);
        }
        for (const ref of window.LLFilesStore.shardRefs()) blobs.push(ref);
        try {
            await fetch(this.config.filesReconcileUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': this.config.csrf },
                body: JSON.stringify({ blobs: [...new Set(blobs)], allow_empty: 1 }),
            });
        } catch { /* best effort */ }
    },

    fmtSize(n) {
        if (n < 1024) return `${n} B`;
        if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
        return `${(n / 1024 / 1024).toFixed(1)} MB`;
    },

    unlock() {
        this.$dispatch('vault-panel');
    },
});
