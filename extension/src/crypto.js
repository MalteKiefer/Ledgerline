import { checkKdf, openSealedManifest, padManifest } from '../../resources/js/shared/vault-format.js';
// Vault crypto for the extension — a faithful subset of the web app's vault.js,
// so a passphrase derives the exact same vault key and the sealed manifest opens
// identically. libsodium runs only here (in the background service worker).
import _sodium from 'libsodium-wrappers-sumo';
import { canonicalJSON } from './canonical-json.js';
import { hybridUnwrap } from './pq-kem.js';

// Store v3 crypto-suite id (§6.1), mirrors vault.js SUITE. Every sealed manifest
// carries it; an unknown suite fails closed (never guessed).
const SUITE = 1;

let sodium = null;
async function ready() {
    if (! sodium) { await _sodium.ready; sodium = _sodium; }
    return sodium;
}

const unb64 = (s) => sodium.from_base64(s, sodium.base64_variants.ORIGINAL);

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

function open(cipherB64, nonceB64, key) {
    const out = sodium.crypto_secretbox_open_easy(unb64(cipherB64), unb64(nonceB64), key);
    if (out === false) throw new Error('decrypt failed');
    return out;
}

/**
 * Derive the vault key from the passphrase + the server's KDF params, then
 * unwrap it. Throws on a wrong passphrase. Returns raw VK bytes (Uint8Array).
 * @param {object} vault  /api/v1/vault payload
 */
export async function deriveVaultKey(passphrase, vault) {
    await ready();
    checkKdf(vault);
    const kek = deriveKek(passphrase, unb64(vault.salt), vault.kdf_ops, vault.kdf_mem);
    try {
        const key = open(vault.wrapped_vault_key, vault.wrap_nonce, kek);
        if (key.length !== 32) throw new Error('Invalid vault key');
        return key;
    } finally { kek.fill(0); }
}

/** Open a sealed module store (a /store/<module> ciphertext) with the VK.
 *  Shared-vault stores are sealed identically (sealVaultManifest mirrors
 *  sealManifest), so the same opener works with a per-vault key. */
export async function openManifest(ciphertext, vkBytes) {
    await ready();
    return openSealedManifest(sodium, ciphertext, vkBytes);
}

/** Recover our X25519 identity secret key: it is stored as a VK-sealed
 *  {c,n} JSON blob (vault.js ensureIdentityKeys). Returns raw sk bytes. */
export async function unwrapIdentitySecret(wrappedJson, vkBytes) {
    await ready();
    const { c, n } = JSON.parse(wrappedJson);
    return open(c, n, vkBytes);
}

/** Recover our ML-KEM-768 identity SEED (Store v3 hybrid identity): stored as a
 *  VK-sealed {c,n} JSON blob (vault.js ensureIdentityKeys). Returns the raw 64-byte
 *  FIPS-203 seed; the dk is regenerated from it via keygen(seed) at unwrap time. */
export async function unwrapMlkemSecret(wrappedJson, vkBytes) {
    await ready();
    const { c, n } = JSON.parse(wrappedJson);
    return open(c, n, vkBytes);
}

/** Recover a per-vault key hybrid-wrapped to our identity (Store v3, §6.3).
 *  The web app wraps VK_vault to {suite,epk,kem_ct,c,n} via X25519+ML-KEM-768;
 *  we unwrap with our X25519 sk + ML-KEM 64-byte seed (dk regenerated from seed).
 *  Context matches the web (default ''). Fail-closed on unknown suite / wrong keys. */
export async function unwrapVaultKey(wrappedStr, ownSkBytes, ownMlkemSeed, context = '') {
    await ready();
    const env = typeof wrappedStr === 'string' ? JSON.parse(wrappedStr) : wrappedStr;
    return hybridUnwrap(env, sodium.to_base64(ownSkBytes, sodium.base64_variants.ORIGINAL), ownMlkemSeed, context);
}

/**
 * Seal a module store object back into a {suite,c,n} JSON string, identical
 * to vault.js sealManifest: canonical JSON (§5.2) payload, Padmé-padded (4 KiB
 * floor), XSalsa20 secretbox, suite-tagged envelope (§6.1).
 */
export async function sealManifest(obj, vkBytes) {
    await ready();
    const raw = padManifest(canonicalJSON(obj));
    const nonce = sodium.randombytes_buf(sodium.crypto_secretbox_NONCEBYTES);
    const cipher = sodium.crypto_secretbox_easy(raw, nonce, vkBytes);
    return JSON.stringify({
        suite: SUITE,
        c: sodium.to_base64(cipher, sodium.base64_variants.ORIGINAL),
        n: sodium.to_base64(nonce, sodium.base64_variants.ORIGINAL),
    });
}

export async function b64(bytes) { await ready(); return sodium.to_base64(bytes, sodium.base64_variants.ORIGINAL); }
export async function fromB64(str) { await ready(); return sodium.from_base64(str, sodium.base64_variants.ORIGINAL); }
