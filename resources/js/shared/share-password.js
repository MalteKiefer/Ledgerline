import { ShareCrypto, vaultCryptoPrimitives } from '../vault';

// Password protected links use the random fragment as secret input and salt.
// Only the owner's encrypted index retains the derived key for later edits.
const prefix = 'argon2id-v1:';

export async function deriveShareKey(fragment, password) {
    const { deriveKek, b64, unb64, SALTBYTES } = await vaultCryptoPrimitives();
    const seed = unb64(fragment);
    if (seed.length !== 32 || password.length < 4 || password.length > 200) throw new Error('Invalid share credentials');
    const key = deriveKek('Ledgerline share v1:' + fragment + ':' + password, seed.slice(0, SALTBYTES), 3, 64 * 1024 * 1024);
    try { return b64(key); } finally { key.fill(0); }
}

export async function shareKeys(sk, password, previous = {}) {
    const protectedKey = password ? await deriveShareKey(sk, password) : previous.protectedKey;
    // Never silently remove protection from a legacy password link.
    if (previous.hasPassword && ! protectedKey) throw new Error('Set a new share password');
    return { sk, protectedKey: protectedKey || null, hasPassword: !!protectedKey };
}

export function sealLabel(sealed, keys) {
    return keys.hasPassword ? prefix + sealed : sealed;
}

export const requiresPassword = sealed => sealed.startsWith(prefix);

export async function openShare(sealed, fragment, password) {
    const protectedLink = requiresPassword(sealed);
    const key = protectedLink ? await deriveShareKey(fragment, password) : fragment;
    const bytes = await ShareCrypto.unwrap(protectedLink ? sealed.slice(prefix.length) : sealed, key);
    return { key, manifest: JSON.parse(new TextDecoder().decode(bytes)) };
}
