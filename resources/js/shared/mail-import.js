import { VaultShareCrypto } from '../vault.js';
import { splitMessage } from './mime.js';

// Derive a domain-separated MAC key. A plain SHA256 would let the server test
// whether a known message was imported. Retries must survive a vault rewrap.
export async function mailTag(vaultKey, bytes) {
    const key = await crypto.subtle.importKey('raw', vaultKey, 'HKDF', false, ['deriveKey']);
    const mac = await crypto.subtle.deriveKey({
        name: 'HKDF', hash: 'SHA-256', salt: new Uint8Array(),
        info: new TextEncoder().encode('ledgerline/mail/dedup/v1'),
    }, key, { name: 'HMAC', hash: 'SHA-256', length: 256 }, false, ['sign']);
    const tag = new Uint8Array(await crypto.subtle.sign('HMAC', mac, bytes));
    return Array.from(tag, (b) => b.toString(16).padStart(2, '0')).join('');
}

// Authenticate the wrap against our private identity before sending anything.
// A server can supply a replacement public key and its matching fingerprint.
export async function sealForOwner(bytes, vault) {
    const identity = await vault.ensureIdentityKeys();
    const sealed = await vault.sealMailBlob(bytes);
    await VaultShareCrypto.unwrapVaultKey(sealed.sealedKey, identity.sk, identity.mlkemSeed);
    if (!vault.unlocked()) throw new Error('Vault locked');
    return sealed;
}

export async function sealEml(file, vault) {
    if (!vault.unlocked() || file.size === 0 || file.size > 32 * 1024 * 1024 || !/\.eml$/i.test(file.name)) {
        throw new Error('Invalid EML or locked vault');
    }
    const key = vault.vk;
    const bytes = new Uint8Array(await file.arrayBuffer());
    try {
        const { headers } = splitMessage(bytes.subarray(0, 65536));
        if (!['from', 'date', 'message-id', 'subject', 'to'].some((h) => headers[h])) throw new Error('Missing mail headers');
        const tag = await mailTag(key, bytes);
        const sealed = await sealForOwner(bytes, vault);
        if (!vault.unlocked() || vault.vk !== key) throw new Error('Vault changed');
        const form = new FormData();
        form.append('file', new Blob([sealed.blob], { type: 'application/octet-stream' }), 'sealed.bin');
        form.append('sealed_key', sealed.sealedKey);
        form.append('dedup', tag);
        return form;
    } finally {
        bytes.fill(0);
    }
}
