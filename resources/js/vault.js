import { unwrapDevice, wrapDevice } from './shared/device-wrap.js';
import { checkKdf, decryptFrames, openSealedManifest, padManifest } from './shared/vault-format.js';
/**
 * Zero-knowledge encryption vault (client-side only).
 *
 * Key hierarchy, all handled in the browser:
 *   passphrase --Argon2id--> KEK --unwrap--> Vault Key (VK)
 *   VK --wraps--> per-file keys, file metadata, folder names
 *
 * The server only ever receives ciphertext and the public KDF parameters. The
 * passphrase, recovery code and vault key never leave this module.
 */

import { canonicalJSON } from './shared/canonical-json.js';

// Store v3 crypto-suite id (§6.1). Every sealed manifest carries it; an unknown
// suite fails closed (never guessed). The post-quantum hybrid KEM (pq-kem.js) is
// dynamically imported only where identity/sharing needs it, so ML-KEM stays out
// of the startup bundle.
const SUITE = 1;

let sodium = null;
const CACHE_KEY = 'vault.wrapped.v2';
const LOCK_EVENT = 'vault.lock.v2';
const IDLE = 'vault.activeUntil';
let generation = 0;
let pendingRecovery = null;

function readLocal(name) {
    try { return localStorage.getItem(name); } catch { return null; }
}

function cacheContext(mode, version, until, epoch) {
    const owner = mode === 'trusted' ? currentUser() : currentOwner();
    if (!owner || !Number.isSafeInteger(version)) throw new Error('Missing vault owner or version');
    return JSON.stringify(['ledgerline/device/v2', owner, mode, version, until, epoch]);
}

function assertActive(ticket) {
    if (ticket !== generation) throw new Error('Vault locked');
}

// Idle timeout (minutes) is configurable in Security settings; default 10.
function idleMs() {
    const meta = document.querySelector('meta[name="vault-idle-minutes"]')?.getAttribute('content');
    const minutes = Number(meta) >= 1 && Number(meta) <= 1440 ? Number(meta) : 10;
    return minutes * 60 * 1000;
}

// How long a "trusted device" stays unlocked across browser restarts (days),
// configurable in Security settings; default 7.
function rememberDays() {
    const meta = document.querySelector('meta[name="vault-remember-days"]')?.getAttribute('content');
    return Number(meta) >= 1 && Number(meta) <= 365 ? Number(meta) : 7;
}

// Per-login token the cached vault key is bound to. Empty when signed out. A
// cached key only counts if its stored owner matches the current login, so the
// key cannot survive a logout + new login (nor be reused by a different login).
function currentOwner() {
    return document.querySelector('meta[name="vault-owner"]')?.getAttribute('content') || '';
}

// Stable per-user tag for the trusted persisted key: survives a session refresh
// (so a 7-day stay-unlocked works) but not a different login on the browser.
function currentUser() {
    return document.querySelector('meta[name="vault-user"]')?.getAttribute('content') || '';
}

const b64 = (bytes) => sodium.to_base64(bytes, sodium.base64_variants.ORIGINAL);
const unb64 = (str) => sodium.from_base64(str, sodium.base64_variants.ORIGINAL);

// Secretstream message size for file content.
const CHUNK = 4 * 1024 * 1024;

/**
 * Padmé (Nikitin et al.): round n up so at most O(log log n) size bits leak.
 * Extracted as a module-level helper so both Vault and VaultShareCrypto can
 * use it without copy-pasting the algorithm.
 */
function padme(n) {
    if (n < 2) return n;
    const e = Math.floor(Math.log2(n));
    const s = Math.floor(Math.log2(e)) + 1;
    const step = Math.pow(2, e - s);
    return Math.ceil(n / step) * step;
}

// Little-endian uint32 length prefix framing each ciphertext chunk.
function u32le(n) {
    return new Uint8Array([n & 0xff, (n >>> 8) & 0xff, (n >>> 16) & 0xff, (n >>> 24) & 0xff]);
}

// libsodium (the ~400 KB sumo/WASM build) is the single heaviest dependency and
// is only needed once the vault is actually used, so it is code-split out of the
// initial bundle and loaded on the first crypto call. Every public Vault method
// awaits ready() before touching `sodium`, so nothing runs before it resolves.
async function ready() {
    if (! sodium) {
        const mod = await import('libsodium-wrappers-sumo');
        const s = mod.default ?? mod;
        await s.ready;
        sodium = s;
    }
    return sodium;
}

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

async function api(method, body = null) {
    const res = await fetch('/vault', {
        cache: 'no-store',
        method,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(body ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() } : {}),
        },
        body: body ? JSON.stringify(body) : null,
    });
    if (!res.ok) {
        const err = new Error('vault request failed');
        err.status = res.status;
        if (res.status === 422) {
            const invalid = await res.json().catch(() => null);
            err.accountPassword = Array.isArray(invalid?.errors?.current_password);
        }
        throw err;
    }
    return res.json();
}

/** Argon2id: passphrase + salt -> 32-byte key-encryption key. */
function deriveKek(passphrase, salt, ops, mem) {
    return sodium.crypto_pwhash(
        sodium.crypto_secretbox_KEYBYTES,
        passphrase,
        salt,
        ops,
        mem,
        sodium.crypto_pwhash_ALG_ARGON2ID13,
    );
}

function seal(data, key) {
    const nonce = sodium.randombytes_buf(sodium.crypto_secretbox_NONCEBYTES);
    return { cipher: b64(sodium.crypto_secretbox_easy(data, nonce, key)), nonce: b64(nonce) };
}

function open(cipherB64, nonceB64, key) {
    const out = sodium.crypto_secretbox_open_easy(unb64(cipherB64), unb64(nonceB64), key);
    if (out === false) {
        throw new Error('decrypt failed');
    }
    return out;
}

/**
 * Minimal crypto primitives used by vault-export.js (and potentially other
 * consumers that need raw Argon2id + secretbox without the full Vault object).
 * Returns an object with ready-to-call helpers after ensuring libsodium loaded.
 */
export async function vaultCryptoPrimitives() {
    const s = await ready();
    return {
        /** base64-encode raw bytes → standard (non-URL-safe) base64 string */
        b64: (bytes) => s.to_base64(bytes, s.base64_variants.ORIGINAL),
        /** decode standard base64 string → Uint8Array */
        unb64: (str) => s.from_base64(str, s.base64_variants.ORIGINAL),
        /** Argon2id: passphrase + salt → 32-byte key */
        deriveKek: (passphrase, salt, ops, mem) => s.crypto_pwhash(
            s.crypto_secretbox_KEYBYTES,
            passphrase,
            salt,
            ops,
            mem,
            s.crypto_pwhash_ALG_ARGON2ID13,
        ),
        /** XChaCha20-Poly1305 secretbox seal → {cipher, nonce} both base64 */
        seal: (data, key) => {
            const nonce = s.randombytes_buf(s.crypto_secretbox_NONCEBYTES);
            return {
                cipher: s.to_base64(s.crypto_secretbox_easy(data, nonce, key), s.base64_variants.ORIGINAL),
                nonce: s.to_base64(nonce, s.base64_variants.ORIGINAL),
            };
        },
        /** XChaCha20-Poly1305 secretbox open → Uint8Array; throws on auth failure */
        open: (cipherB64, nonceB64, key) => {
            const out = s.crypto_secretbox_open_easy(
                s.from_base64(cipherB64, s.base64_variants.ORIGINAL),
                s.from_base64(nonceB64, s.base64_variants.ORIGINAL),
                key,
            );
            if (out === false) throw new Error('decrypt failed');
            return out;
        },
        /** Generate n random bytes */
        randomBytes: (n) => s.randombytes_buf(n),
        /** Encode Uint8Array to UTF-8 string */
        toString: (bytes) => s.to_string(bytes),
        /** Encode UTF-8 string to Uint8Array */
        fromString: (str) => s.from_string(str),
        /** KDF parameter: ops limit SENSITIVE */
        OPSLIMIT_SENSITIVE: s.crypto_pwhash_OPSLIMIT_SENSITIVE,
        /** KDF parameter: mem limit MODERATE (256 MiB) */
        MEMLIMIT_MODERATE: s.crypto_pwhash_MEMLIMIT_MODERATE,
        /** Salt length for Argon2id */
        SALTBYTES: s.crypto_pwhash_SALTBYTES,
    };
}

/**
 * Crypto for public share links, independent of the vault key. A share carries
 * its own random share key (SK) that lives only in the link fragment. At share
 * time the owner unwraps each blob's per-file key with the vault key and re-wraps
 * it under SK; a public visitor (who has SK from the fragment but no vault key)
 * unwraps it back and decrypts the blob. The server never sees SK.
 */
export const ShareCrypto = {
    async ready() { await ready(); },

    /** Fresh 32-byte share key, base64 — goes in the link fragment only. */
    async newKey() { await ready(); return b64(sodium.randombytes_buf(sodium.crypto_secretbox_KEYBYTES)); },

    /** Seal a raw per-file key under the share key → JSON {c,n} for the manifest. */
    async wrap(rawFk, skB64) {
        await ready();
        const s = seal(rawFk, unb64(skB64));
        return JSON.stringify({ c: s.cipher, n: s.nonce });
    },

    /** Recover a raw per-file key from a manifest entry using the share key. */
    async unwrap(sealedJson, skB64) {
        await ready();
        const w = JSON.parse(sealedJson);
        return open(w.c, w.n, unb64(skB64));
    },

    /** Decrypt a blob's framed secretstream ciphertext with a raw per-file key. */
    async decrypt(buffer, rawFk) {
        await ready();
        return decryptFrames(sodium, buffer, rawFk);
    },
};

/**
 * Crypto primitives for ZK cross-user vault sharing. DISTINCT from ShareCrypto
 * (which handles public share links). This object handles:
 *   - identity keypairs (x25519) for wrapping per-vault keys to specific users
 *   - anonymous sealed-box wrap/unwrap (crypto_box_seal)
 *   - sealed vault manifests keyed by an arbitrary vault key (not the owner VK)
 *
 * All methods are async and call ready() internally, matching the ShareCrypto
 * convention so callers can await each call without managing sodium state.
 */
export const VaultShareCrypto = {
    /** Ensure libsodium is loaded. Called at the start of every method. */
    async ready() { await ready(); },

    /**
     * Generate a fresh hybrid identity (Store v3 §6.3): an X25519 keypair plus an
     * ML-KEM-768 keypair. Returns { pub: base64, sk: Uint8Array, mlkemEk: base64,
     * mlkemSeed: Uint8Array } — the ML-KEM secret is the 64-byte FIPS-203 seed
     * (portable across clients); secrets are raw bytes kept in memory only.
     */
    async newIdentity() {
        await ready();
        const { mlkemKeypair } = await import('./shared/pq-kem.js');
        const kp = sodium.crypto_box_keypair();
        const { ek, seed } = await mlkemKeypair();
        return { pub: b64(kp.publicKey), sk: kp.privateKey, mlkemEk: ek, mlkemSeed: seed };
    },

    /** Fresh 32-byte vault key, base64. */
    async newVaultKey() {
        await ready();
        return b64(sodium.randombytes_buf(sodium.crypto_secretbox_KEYBYTES));
    },

    /**
     * Wrap a vault key to a recipient using the Store v3 post-quantum hybrid KEM
     * (§6.3): X25519 + ML-KEM-768, combined via HKDF-SHA256. The sender needs the
     * recipient's X25519 public key AND ML-KEM encapsulation key (from
     * resolve-recipient). Returns the JSON-stringified envelope {suite,epk,kem_ct,c,n}
     * — an opaque string the server stores in wrapped_vault_key.
     *
     * `context` domain-separates the wrap (e.g. the vault id) and must match on unwrap.
     */
    async wrapVaultKeyFor(vkB64, recipientPubB64, recipientMlkemEk, context = '') {
        await ready();
        const { hybridWrap } = await import('./shared/pq-kem.js');
        const env = await hybridWrap(unb64(vkB64), recipientPubB64, recipientMlkemEk, context);
        return JSON.stringify(env);
    },

    /**
     * Unwrap a hybrid-KEM vault-key envelope with the recipient's own secret
     * identity keys. `ownSkBytes` is the raw X25519 secret key; `ownMlkemSeed` the
     * 64-byte ML-KEM-768 seed (both from ensureIdentityKeys). Returns the vault key
     * as base64. Fail-closed on unknown suite or authentication failure.
     */
    async unwrapVaultKey(wrappedStr, ownSkBytes, ownMlkemSeed, context = '') {
        await ready();
        const { hybridUnwrap } = await import('./shared/pq-kem.js');
        const env = JSON.parse(wrappedStr);
        const out = await hybridUnwrap(env, b64(ownSkBytes), ownMlkemSeed, context);
        return b64(out);
    },

    /**
     * Short deterministic fingerprint for TOFU display/verification.
     * Returns 32-character lowercase hex (16 bytes via BLAKE2b).
     */
    async fingerprint(pubB64, mlkemB64) {
        await ready();
        const ec = unb64(pubB64);
        const pq = unb64(mlkemB64);
        if (ec.length !== 32 || pq.length !== 1184) throw new Error('Invalid hybrid identity');
        return sodium.to_hex(sodium.crypto_generichash(16, new Uint8Array([...ec, ...pq])));
    },

    async verifyMembers(members) {
        const own = await Vault.ensureIdentityKeys();
        const pins = window.LLModuleStore.sharing;
        if (!pins.loaded) await pins.load();
        for (const member of members) {
            if (member.public_key === own.pub && member.mlkem_public_key === own.mlkemEk) continue;
            const actual = await this.fingerprint(member.public_key, member.mlkem_public_key);
            if (actual !== pins.data.knownFingerprints[member.user_id]) throw new Error('Unverified recipient');
        }
    },

    /**
     * Seal an object as a Padmé-padded manifest keyed by an arbitrary vault key
     * (not the owner's VK). Mirrors Vault.sealManifest but accepts any key bytes.
     * Returns a JSON string { c, n }.
     */
    async sealVaultManifest(obj, vkBytes) {
        await ready();
        // Store v3 (§6.1/§5.2): canonical JSON + suite envelope, Padmé-padded.
        const m = seal(padManifest(canonicalJSON(obj)), vkBytes);
        return JSON.stringify({ suite: SUITE, c: m.cipher, n: m.nonce });
    },

    /**
     * Open a sealed vault manifest string back into an object.
     * Mirrors Vault.openManifest but accepts any key bytes. Fail-closed on suite.
     */
    async openVaultManifest(str, vkBytes) {
        await ready();
        return openSealedManifest(sodium, str, vkBytes);
    },
};

function unwrapPassphrase(passphrase, record) {
    if (!record.configured) throw new Error('No vault');
    checkKdf(record);
    const kek = deriveKek(passphrase, unb64(record.salt), record.kdf_ops, record.kdf_mem);
    try { return open(record.wrapped_vault_key, record.wrap_nonce, kek); }
    finally { kek.fill(0); }
}

async function provision(method, vk, passphrase, version, accountPassword) {
    if (typeof passphrase !== 'string' || passphrase.length < 10 || passphrase.length > 4096) throw new Error('Invalid passphrase');
    const salt = sodium.randombytes_buf(sodium.crypto_pwhash_SALTBYTES);
    const ops = sodium.crypto_pwhash_OPSLIMIT_SENSITIVE;
    const mem = sodium.crypto_pwhash_MEMLIMIT_MODERATE;
    const kek = deriveKek(passphrase, salt, ops, mem);
    const code = sodium.randombytes_buf(32);
    const recoveryKey = sodium.crypto_generichash(32, code);
    try {
        const wrapped = seal(vk, kek);
        const recovery = seal(vk, recoveryKey);
        kek.fill(0);
        recoveryKey.fill(0);
        const response = await api(method, {
            salt: b64(salt), kdf_ops: ops, kdf_mem: mem,
            wrapped_vault_key: wrapped.cipher, wrap_nonce: wrapped.nonce,
            wrapped_vault_key_recovery: recovery.cipher, recovery_nonce: recovery.nonce,
            expected_version: version,
            ...(method === 'PUT' ? { current_password: accountPassword } : {}),
        });
        if (response.configured !== true || (method === 'PUT' && response.version !== version + 1)) {
            throw new Error('Vault update failed');
        }
        return sodium.to_hex(code).replace(/(.{4})/g, '$1 ').trim();
    } finally { kek.fill(0); recoveryKey.fill(0); code.fill(0); }
}

export const Vault = {
    vk: null,
    mode: 'public',
    lockEvent: LOCK_EVENT,
    _idle: 0,
    _until: 0,
    _epoch: null,

    async ready() { return ready(); },

    async boot() {
        const ticket = generation;
        // Never restore the old plaintext tab cache, even on an offline page.
        try {
            for (const name of ['vault.vk', 'vault.vk.owner', 'vault.vk.expires', 'vault.locked']) sessionStorage.removeItem(name);
        } catch { /* memory-only browser */ }
        const status = await this.status();
        if (!status.configured || !currentOwner() || !currentUser()) return status;
        const epoch = readLocal(LOCK_EVENT);
        const idle = Number(readLocal(IDLE));
        if (!Number.isSafeInteger(idle) || idle <= Date.now()) {
            try {
                sessionStorage.removeItem(CACHE_KEY);
                localStorage.removeItem(CACHE_KEY);
            } catch { /* storage disabled */ }
            return status;
        }
        try {
            if (sessionStorage.getItem('vault.requireUnlock')) return status;
            const tab = sessionStorage.getItem(CACHE_KEY);
            const mode = tab ? 'public' : 'trusted';
            const record = JSON.parse(tab || readLocal(CACHE_KEY) || 'null');
            if (!record || !Number.isSafeInteger(record.until) || record.until <= Date.now()) return status;
            const key = await unwrapDevice(record, cacheContext(mode, status.version, record.until, epoch));
            await ready();
            if (ticket !== generation || epoch !== readLocal(LOCK_EVENT) || idle <= Date.now() ||
                record.until <= Date.now() || key.length !== 32) { key.fill(0); return status; }
            this.wrapVersion = status.version;
            this.mode = mode;
            this._epoch = epoch;
            this._until = record.until;
            this._idle = idle;
            this.vk = key;
        } catch { /* stale version, different login or unavailable storage: require passphrase */ }
        return status;
    },

    unlocked() { return this.vk !== null; },

    async _apply(key, remember, version, ticket = generation) {
        if (ticket !== generation || key.length !== 32) { key.fill(0); throw new Error('Invalid vault session'); }
        const mode = remember ? 'trusted' : 'public';
        const until = remember ? Date.now() + rememberDays() * 86400000 : Number.MAX_SAFE_INTEGER;
        const epoch = readLocal(LOCK_EVENT);
        try {
            sessionStorage.removeItem(CACHE_KEY);
            sessionStorage.removeItem('vault.requireUnlock');
            localStorage.removeItem(CACHE_KEY);
            const wrapped = await wrapDevice(key, cacheContext(mode, version, until, epoch));
            if (ticket === generation && epoch === readLocal(LOCK_EVENT)) {
                const storage = remember ? localStorage : sessionStorage;
                storage.setItem(CACHE_KEY, JSON.stringify({ ...wrapped, until }));
            }
        } catch { /* no persistent storage: keep only the in-memory key */ }
        if (ticket !== generation || epoch !== readLocal(LOCK_EVENT)) { key.fill(0); throw new Error('Vault locked'); }
        this.vk?.fill(0);
        this.vk = key;
        this.wrapVersion = version;
        this.mode = mode;
        this._epoch = epoch;
        this._until = until;
        this._idle = Date.now() + idleMs();
        try { localStorage.setItem(IDLE, String(this._idle)); } catch { /* memory only */ }
    },

    touch() {
        if (!this.vk || this.expired()) return;
        this._idle = Date.now() + idleMs();
        try { localStorage.setItem(IDLE, String(this._idle)); } catch { /* memory only */ }
    },

    expiresAt() {
        const shared = Number(readLocal(IDLE));
        return Math.min(this._until, Number.isSafeInteger(shared) && shared > 0 ? shared : this._idle);
    },

    expired() {
        if (pendingRecovery && pendingRecovery.expires <= Date.now()) return true;
        return !!this.vk && (this._epoch !== readLocal(LOCK_EVENT) || Date.now() >= this.expiresAt());
    },

    cancelRecovery() {
        pendingRecovery?.key.fill(0);
        pendingRecovery = null;
    },

    broadcastLock() {
        try {
            localStorage.setItem(LOCK_EVENT, crypto.randomUUID());
            localStorage.removeItem(CACHE_KEY);
            localStorage.removeItem(IDLE);
        } catch { /* storage disabled */ }
        if (typeof window !== 'undefined') window.dispatchEvent?.(new Event('ledgerline-vault-lock'));
    },

    // Invalidate pending unlocks immediately, even while pending edits flush.
    beginLock(broadcast = true) {
        generation++;
        this.cancelRecovery();
        try {
            sessionStorage.removeItem(CACHE_KEY);
            sessionStorage.setItem('vault.requireUnlock', '1');
        } catch { /* storage disabled */ }
        if (broadcast) this.broadcastLock();
    },

    lock(broadcast = true) {
        this.beginLock(broadcast);
        this.vk?.fill(0);
        this._idKeys?.sk.fill(0);
        this._idKeys?.mlkemSeed.fill(0);
        this.vk = this._idKeys = this._idKeysPromise = null;
        this.wrapVersion = null;
        this.mode = 'public';
    },

    async status() { return api('GET'); },

    async setup(passphrase, remember = false) {
        const ticket = generation;
        await ready();
        assertActive(ticket);
        const key = sodium.randombytes_buf(32);
        try {
            const code = await provision('POST', key, passphrase);
            await this._apply(key, remember, 0, ticket);
            return code;
        } catch (error) { key.fill(0); throw error; }
    },

    async unlock(passphrase, remember = false) {
        const ticket = generation;
        await ready();
        const record = await this.status();
        assertActive(ticket);
        await this._apply(unwrapPassphrase(passphrase, record), remember, record.version, ticket);
    },

    // Keep recovery separate from the active vault until the replacement
    // passphrase and recovery wrap have both been committed.
    async recover(code, remember = false) {
        const ticket = generation;
        this.cancelRecovery();
        const hex = code.replace(/\s+/g, '');
        if (!/^[\da-f]{64}$/i.test(hex)) throw new Error('Invalid recovery code');
        await ready();
        const record = await this.status();
        assertActive(ticket);
        if (!record.configured || !record.has_recovery) throw new Error('No recovery');
        const bytes = sodium.from_hex(hex);
        const recoveryKey = sodium.crypto_generichash(32, bytes);
        try {
            const key = open(record.wrapped_vault_key_recovery, record.recovery_nonce, recoveryKey);
            if (key.length !== 32) throw new Error('Invalid vault key');
            pendingRecovery = { key, remember, version: record.version, expires: Date.now() + idleMs() };
        } finally { bytes.fill(0); recoveryKey.fill(0); }
    },

    async changePassphrase(currentPass, newPass, accountPassword) {
        const ticket = generation;
        await ready();
        const record = await this.status();
        assertActive(ticket);
        const key = unwrapPassphrase(currentPass, record);
        try { return await this._rotate(key, record.version, newPass, this.mode === 'trusted', ticket, accountPassword); }
        catch (error) { key.fill(0); throw error; }
    },

    async setPassphrase(newPass, accountPassword) {
        if (!pendingRecovery || pendingRecovery.expires <= Date.now()) {
            this.cancelRecovery();
            throw new Error('Recovery expired');
        }
        const { key, remember, version } = pendingRecovery;
        const code = await this._rotate(key, version, newPass, remember, generation, accountPassword);
        pendingRecovery = null;
        return code;
    },

    async _rotate(key, version, passphrase, remember, ticket, accountPassword) {
        if (key.length !== 32 || !Number.isSafeInteger(version)) throw new Error('Invalid vault');
        const code = await provision('PUT', key, passphrase, version, accountPassword);
        assertActive(ticket);
        this.broadcastLock();
        await this._apply(key, remember, version + 1, ticket);
        return code;
    },

    // ---- Identity keypair (ZK vault sharing) ----

    /**
     * Ensure this user has an x25519 identity keypair registered on the server.
     *
     * Strategy:
     *   1. Return cached {pub, sk} if already loaded this session.
     *   2. Fetch GET /vaults/keys — if the server already has a keypair for this
     *      user, unwrap the stored wrapped_secret_key with the VK (secretbox open)
     *      to recover the private key. This handles the multi-device case: a second
     *      browser recovers the SAME keypair the first browser published.
     *   3. If no server keypair exists, generate a fresh x25519 keypair, wrap the
     *      private key under the VK, and publish via PUT /vaults/keys.
     *
     * Returns { pub: base64, sk: Uint8Array } — sk is raw bytes kept in memory only.
     */

    /**
     * Decrypt one archived mail. `sealedKeyJson` is the message's `sealed_key`
     * (a PQ-hybrid envelope wrapping the per-message secretstream key, sealed to
     * THIS user's own identity public keys at ingest); `buffer` is the raw
     * `/mail/raw/{id}` bytes (secretstream header + framed chunks). Unwraps the
     * per-message key with the user's identity SECRET keys, then opens the
     * framed ciphertext. Returns the plaintext RFC822 message as a Uint8Array.
     */
    async decryptMailBlob(sealedKeyJson, buffer) {
        await ready();
        const id = await this.ensureIdentityKeys();
        const keyB64 = await VaultShareCrypto.unwrapVaultKey(sealedKeyJson, id.sk, id.mlkemSeed);
        return ShareCrypto.decrypt(buffer, unb64(keyB64));
    },

    /**
     * Seal small bytes (a mail ENVELOPE — headers only) to THIS user's own
     * identity public keys, in the SAME framing as an archived mail body
     * (hybrid-wrapped per-message key + framed secretstream) so decryptMailBlob
     * opens it. Used to build the list/search index client-side once, then store
     * it durably. Returns { sealedKey: string, blob: Uint8Array }.
     */
    async sealMailBlob(bytes) {
        await ready();
        const id = await this.ensureIdentityKeys();
        const key = sodium.crypto_secretstream_xchacha20poly1305_keygen();
        const { state, header } = sodium.crypto_secretstream_xchacha20poly1305_init_push(key);
        const cipher = sodium.crypto_secretstream_xchacha20poly1305_push(
            state, bytes, null, sodium.crypto_secretstream_xchacha20poly1305_TAG_FINAL,
        );
        const len = cipher.length;
        const framed = new Uint8Array(header.length + 4 + len);
        framed.set(header, 0);
        framed[header.length] = len & 0xff;
        framed[header.length + 1] = (len >>> 8) & 0xff;
        framed[header.length + 2] = (len >>> 16) & 0xff;
        framed[header.length + 3] = (len >>> 24) & 0xff;
        framed.set(cipher, header.length + 4);
        const { hybridWrap } = await import('./shared/pq-kem.js');
        const env = await hybridWrap(key, id.pub, id.mlkemEk, '');
        return { sealedKey: JSON.stringify(env), blob: framed };
    },

    async ensureIdentityKeys() {
        await ready();

        // 1. In-memory cache — avoids redundant server round-trips.
        if (this._idKeys) {
            return this._idKeys;
        }

        if (! this.vk) {
            throw new Error('vault locked');
        }

        // Single-flight: several modules (files/passwords/dashboard) call this at
        // once on unlock. Without sharing the in-flight promise each fires its own
        // GET /vaults/keys — and a failure (e.g. 429) never populates the cache, so
        // every re-nav retries and the burst spirals into the rate limit. Share one.
        if (this._idKeysPromise) {
            return this._idKeysPromise;
        }
        this._idKeysPromise = this._resolveIdentityKeys().finally(() => { this._idKeysPromise = null; });
        return this._idKeysPromise;
    },

    async _resolveIdentityKeys() {
        const ownerKey = this.vk;
        // 2. Try to recover an existing keypair from the server.
        const existing = await fetch('/vaults/keys', {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (! existing.ok) {
            throw new Error('identity key fetch failed');
        }
        const data = await existing.json();
        if (!ownerKey || this.vk !== ownerKey) throw new Error('Vault locked');

        if (data.public_key && data.wrapped_secret_key) {
            // Verify the server-returned public key matches the stored fingerprint.
            // A malicious server substituting a different public_key would cause
            // future unwraps on incoming invites to fail (DoS only, no plaintext
            // exposure), but we detect and reject it here explicitly.
            const computedFp = await VaultShareCrypto.fingerprint(data.public_key, data.mlkem_public_key);
            if (computedFp !== data.fingerprint) {
                throw new Error('identity key fingerprint mismatch');
            }
            // Store v3 (§6.3): the ML-KEM half must be present too — a v3 identity
            // always publishes both. Recover both secret keys via VK-unwrap.
            if (! data.mlkem_public_key || ! data.wrapped_mlkem_secret_key) {
                throw new Error('identity key state inconsistent (missing ML-KEM material)');
            }
            const wrapped = JSON.parse(data.wrapped_secret_key);
            const sk = open(wrapped.c, wrapped.n, this.vk);
            const wrappedMl = JSON.parse(data.wrapped_mlkem_secret_key);
            const mlkemSeed = open(wrappedMl.c, wrappedMl.n, this.vk);
            const { publicKeyFromSeed } = await import('./shared/pq-kem.js');
            if (b64(sodium.crypto_scalarmult_base(sk)) !== data.public_key ||
                await publicKeyFromSeed(mlkemSeed) !== data.mlkem_public_key || this.vk !== ownerKey) {
                sodium.memzero(sk);
                sodium.memzero(mlkemSeed);
                throw new Error('Identity does not match wrapped secret keys');
            }
            this._idKeys = { pub: data.public_key, sk, mlkemEk: data.mlkem_public_key, mlkemSeed };
            return this._idKeys;
        }

        // Inconsistent server state: public key present but wrapped secret key missing.
        if (data.public_key && ! data.wrapped_secret_key) {
            throw new Error('identity key state inconsistent');
        }

        // 3. No existing keypair — generate a hybrid identity (x25519 + ML-KEM-768),
        //    wrap both secret keys under VK, and publish. pq-kem is imported here so
        //    ML-KEM stays out of the startup bundle.
        const { mlkemKeypair } = await import('./shared/pq-kem.js');
        const kp = sodium.crypto_box_keypair();
        const { ek: mlkemEk, seed: mlkemSeed } = await mlkemKeypair();
        const wrapped = seal(kp.privateKey, this.vk);
        const wrappedMl = seal(mlkemSeed, this.vk);
        const pub = b64(kp.publicKey);
        const fingerprint = await VaultShareCrypto.fingerprint(pub, mlkemEk);

        const res = await fetch('/vaults/keys', {
            method: 'PUT',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrf(),
            },
            body: JSON.stringify({
                public_key: pub,
                wrapped_secret_key: JSON.stringify({ c: wrapped.cipher, n: wrapped.nonce }),
                fingerprint,
                mlkem_public_key: mlkemEk,
                wrapped_mlkem_secret_key: JSON.stringify({ c: wrappedMl.cipher, n: wrappedMl.nonce }),
            }),
        });

        if (! res.ok) {
            throw new Error('identity key publish failed');
        }

        if (this.vk !== ownerKey) throw new Error('Vault locked');
        this._idKeys = { pub, sk: kp.privateKey, mlkemEk, mlkemSeed };
        return this._idKeys;
    },

    // ---- Data operations (used by later phases) ----

    encryptMeta(obj) {
        return seal(sodium.from_string(JSON.stringify(obj)), this.vk);
    },

    /**
     * Seal a metadata object under an explicit vault key. Mirrors encryptMeta
     * but accepts any key bytes instead of always using this.vk.
     * Returns a JSON string {c,n}.
     */
    sealMetaWith(obj, vk) { const w = seal(sodium.from_string(JSON.stringify(obj)), vk); return JSON.stringify({ c: w.cipher, n: w.nonce }); },

    /**
     * Encrypt raw bytes with a fresh per-file key and wrap that key + metadata
     * under an EXPLICIT vault key (vk). Generalises encryptContent so shared
     * folders can use their own VK_folder instead of the personal this.vk.
     *
     * @returns {{blob: Blob, encMeta: string, encFileKey: string}}
     */
    encryptContentWith(bytes, { name, mime }, vk) {
        const fk = sodium.crypto_secretstream_xchacha20poly1305_keygen();
        const { state, header } = sodium.crypto_secretstream_xchacha20poly1305_init_push(fk);
        const parts = [header];
        const total = bytes.length;
        for (let off = 0; off < total || off === 0; ) {
            const end = Math.min(off + CHUNK, total);
            const last = end >= total;
            const cipher = sodium.crypto_secretstream_xchacha20poly1305_push(
                state, bytes.subarray(off, end), null,
                last ? sodium.crypto_secretstream_xchacha20poly1305_TAG_FINAL : sodium.crypto_secretstream_xchacha20poly1305_TAG_MESSAGE,
            );
            parts.push(u32le(cipher.length), cipher);
            off = end;
            if (last) break;
        }
        const encFileKey = seal(fk, vk);
        const encMeta = seal(sodium.from_string(JSON.stringify({ name, mime: mime || 'application/octet-stream', size: total })), vk);
        return {
            blob: new Blob(parts, { type: 'application/octet-stream' }),
            encMeta: JSON.stringify({ c: encMeta.cipher, n: encMeta.nonce }),
            encFileKey: JSON.stringify({ c: encFileKey.cipher, n: encFileKey.nonce }),
        };
    },

    /**
     * Decrypt ciphertext bytes under an EXPLICIT vault key (vk).
     * Generalises decryptFile so shared folders can pass their VK_folder.
     */
    decryptFileWith(buffer, encFileKey, vk) {
        const wrapped = JSON.parse(encFileKey);
        const fk = open(wrapped.c, wrapped.n, vk);
        return decryptFrames(sodium, buffer, fk);
    },

    /**
     * Unwrap a blob's per-file key under an EXPLICIT vault key (vk).
     * Generalises unwrapContentKey for shared folders.
     */
    unwrapContentKeyWith(encFileKey, vk) { const w = JSON.parse(encFileKey); return open(w.c, w.n, vk); },

    /**
     * Seal a raw per-file key (Uint8Array) under an EXPLICIT vault key (vk).
     * Returns a JSON string {c,n} — the same format produced by encryptContentWith
     * and consumed by unwrapContentKeyWith / decryptFileWith. Used to re-wrap an
     * existing per-file key under a different vault key (e.g. VK_folder on
     * personal-to-shared folder conversion). Ciphertext bytes are unchanged; only
     * the key wrapping changes.
     */
    sealContentKeyWith(rawKey, vk) { const w = seal(rawKey, vk); return JSON.stringify({ c: w.cipher, n: w.nonce }); },

    /**
     * Begin a streaming decryption under an EXPLICIT vault key (vk).
     * Generalises beginDecrypt for shared folders.
     */
    beginDecryptWith(encFileKey, vk) {
        const wrapped = JSON.parse(encFileKey);
        const fk = open(wrapped.c, wrapped.n, vk);
        let state = null;
        return {
            headerLen: sodium.crypto_secretstream_xchacha20poly1305_HEADERBYTES,
            start(header) {
                try { state = sodium.crypto_secretstream_xchacha20poly1305_init_pull(header, fk); }
                finally { fk.fill(0); }
            },
            pull(cipherMsg) {
                const res = sodium.crypto_secretstream_xchacha20poly1305_pull(state, cipherMsg);
                if (!res || ![sodium.crypto_secretstream_xchacha20poly1305_TAG_MESSAGE, sodium.crypto_secretstream_xchacha20poly1305_TAG_FINAL].includes(res.tag)) throw new Error('decrypt failed');
                return { message: res.message, final: res.tag === sodium.crypto_secretstream_xchacha20poly1305_TAG_FINAL };
            },
            close() { fk.fill(0); },
        };
    },

    /**
     * Begin a streaming content encryption under an EXPLICIT vault key (vk).
     * Generalises newContentEncryptor for shared folders.
     */
    newContentEncryptorWith(vk) {
        const fk = sodium.crypto_secretstream_xchacha20poly1305_keygen();
        const { state, header } = sodium.crypto_secretstream_xchacha20poly1305_init_push(fk);
        return {
            chunkSize: CHUNK,
            header,
            encryptChunk(slice, isLast) {
                const cipher = sodium.crypto_secretstream_xchacha20poly1305_push(
                    state, slice, null,
                    isLast ? sodium.crypto_secretstream_xchacha20poly1305_TAG_FINAL : sodium.crypto_secretstream_xchacha20poly1305_TAG_MESSAGE,
                );
                const frame = new Uint8Array(4 + cipher.length);
                frame.set(u32le(cipher.length), 0);
                frame.set(cipher, 4);
                return frame;
            },
            sealKey() { const w = seal(fk, vk); return JSON.stringify({ c: w.cipher, n: w.nonce }); },
        };
    },

    /**
     * Seal an opaque sealed-store object (a module store, files/gallery root, or
     * share manifest) into a {suite,c,n} JSON string. The JSON
     * is padded with trailing whitespace to a Padmé bucket (leaks only
     * O(log log n) bits — a bounded ~12% overhead — instead of a fixed 4 KiB grid
     * whose relative leak grows with the manifest), with a 4 KiB floor so small
     * manifests don't reveal fine-grained sizes. JSON.parse ignores the padding.
     */
    sealManifest(obj) {
        // Store v3 (§6.1/§5.2): canonical JSON payload, suite-tagged envelope. The
        // canonical bytes are padded with trailing spaces to a Padmé bucket (JSON
        // parse ignores them); the whole thing is secretbox-sealed under VK.
        const m = seal(padManifest(canonicalJSON(obj)), this.vk);
        return JSON.stringify({ suite: SUITE, c: m.cipher, n: m.nonce });
    },

    /** Padmé (Nikitin et al.): round n up so at most O(log log n) size bits leak. */
    _padme(n) { return padme(n); },

    /** Open a sealed manifest string back into the workspace object. Fail-closed on
     *  an unknown suite (never guess the crypto stack). */
    openManifest(enc) {
        return openSealedManifest(sodium, enc, this.vk);
    },

    /** The framed-ciphertext size for a plaintext of `total` bytes: a stream
     *  header, plus each 4 MiB message's auth tag and a 4-byte length prefix.
     *  A zero-byte file still emits one final (empty) message. */
    ciphertextSize(total) {
        const H = sodium.crypto_secretstream_xchacha20poly1305_HEADERBYTES;
        const A = sodium.crypto_secretstream_xchacha20poly1305_ABYTES;
        const chunks = total === 0 ? 1 : Math.ceil(total / CHUNK);

        return H + total + chunks * (A + 4);
    },

    /**
     * Begin a streaming content encryption with a fresh per-file key. The caller
     * feeds plaintext one CHUNK at a time and streams each returned framed
     * ciphertext straight to storage, so neither the whole file nor the whole
     * ciphertext is ever held in memory (constant-memory upload of any size).
     * `chunkSize` is the plaintext slice size the caller must use.
     */
    newContentEncryptor() { return this.newContentEncryptorWith(this.vk); },

    /**
     * Encrypt a File for upload. Content is sealed with a fresh per-file key via
     * secretstream (chunked, TAG_FINAL on the last chunk); the file key is then
     * wrapped with the vault key, and name/mime/size sealed as metadata. Nothing
     * plaintext leaves the browser.
     *
     * @returns {Promise<{blob: Blob, encMeta: string, encFileKey: string}>}
     */
    async encryptFile(file) {
        const fk = sodium.crypto_secretstream_xchacha20poly1305_keygen();
        const { state, header } = sodium.crypto_secretstream_xchacha20poly1305_init_push(fk);

        const parts = [header];
        const total = file.size;
        // Read the plaintext one 4 MiB slice at a time instead of buffering the
        // WHOLE file into memory first — a large file no longer needs ~2-3x its
        // size in RAM (only one slice + the growing ciphertext).
        for (let off = 0; off < total || off === 0;) {
            const end = Math.min(off + CHUNK, total);
            const last = end >= total;
            const slice = new Uint8Array(await file.slice(off, end).arrayBuffer());
            const cipher = sodium.crypto_secretstream_xchacha20poly1305_push(
                state,
                slice,
                null,
                last ? sodium.crypto_secretstream_xchacha20poly1305_TAG_FINAL
                    : sodium.crypto_secretstream_xchacha20poly1305_TAG_MESSAGE,
            );
            parts.push(u32le(cipher.length), cipher);
            off = end;
            if (last) {
                break;
            }
        }

        const encFileKey = seal(fk, this.vk);
        const encMeta = this.encryptMeta({ name: file.name, mime: file.type || 'application/octet-stream', size: total });

        return {
            blob: new Blob(parts, { type: 'application/octet-stream' }),
            encMeta: JSON.stringify({ c: encMeta.cipher, n: encMeta.nonce }),
            encFileKey: JSON.stringify({ c: encFileKey.cipher, n: encFileKey.nonce }),
        };
    },

    /**
     * Seal raw bytes with a fresh per-file key (secretstream, chunked) and wrap
     * that key + the given metadata (name/mime + the byte length) with the vault
     * key. Shared by upload and by re-encrypting an edited file.
     *
     * @returns {{blob: Blob, encMeta: string, encFileKey: string}}
     */
    encryptContent(bytes, meta) { return this.encryptContentWith(bytes, meta, this.vk); },

    /**
     * Begin a streaming decryption: unwrap the file key, then feed the framed
     * ciphertext (header first, then message frames) incrementally. Lets a large
     * download be decrypted + written to disk without holding it all in memory.
     */
    beginDecrypt(encFileKey) { return this.beginDecryptWith(encFileKey, this.vk); },

    /**
     * Unwrap a blob's per-file key with the vault key. Cheap (a single
     * secretbox open of ~40 bytes); used to hand a raw per-blob key to the
     * decrypt worker pool so the vault key itself never leaves this thread.
     */
    unwrapContentKey(encFileKey) { return this.unwrapContentKeyWith(encFileKey, this.vk); },

    /**
     * Decrypt ciphertext bytes (as produced by encryptFile) back to a Uint8Array.
     *
     * @param {ArrayBuffer|Uint8Array} buffer
     * @param {string} encFileKey  JSON {c,n} of the wrapped file key.
     */
    decryptFile(buffer, encFileKey) { return this.decryptFileWith(buffer, encFileKey, this.vk); },
};
