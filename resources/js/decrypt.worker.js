import { decryptFrames } from './shared/vault-format.js';
// Off-main-thread content decryption for the gallery grid. Decrypting every
// thumbnail with libsodium secretstream on the main thread janks the grid on a
// large first load. This worker runs ONLY the secretstream pull: it receives an
// already-unwrapped per-blob key (a per-file symmetric key — NEVER the vault
// key) plus the framed ciphertext, and returns the plaintext bytes. No vault
// key, no DOM, no network.

let sodium = null;

async function ready() {
    if (! sodium) {
        const mod = await import('libsodium-wrappers-sumo');
        const s = mod.default ?? mod;
        await s.ready;
        sodium = s;
    }

    return sodium;
}

self.onmessage = async (e) => {
    const { id, buffer, fk } = e.data;
    try {
        await ready();
        const out = decryptFrames(sodium, buffer, fk);
        self.postMessage({ id, ok: true, buffer: out.buffer }, [out.buffer]);
    } catch (err) {
        self.postMessage({ id, ok: false, error: String((err && err.message) || err) });
    }
};
