import { padmeSize } from './padme.js';

export function checkKdf({ kdf_ops: ops, kdf_mem: mem }) {
    if (!Number.isInteger(ops) || ops < 3 || ops > 4 ||
        !Number.isInteger(mem) || mem < 64 * 1024 ** 2 || mem > 256 * 1024 ** 2) {
        throw new Error('Unsupported vault KDF parameters');
    }
}

export function padManifest(json) {
    const bytes = new TextEncoder().encode(json);
    const padded = new Uint8Array(Math.max(4096, padmeSize(bytes.length + 1)));
    padded.set(bytes);
    padded.fill(32, bytes.length);
    return padded;
}

export function openSealedManifest(sodium, encoded, key) {
    const { suite, c, n } = JSON.parse(encoded);
    if (suite !== 1) throw new Error('Unknown sealed-manifest suite');
    const b64 = sodium.base64_variants.ORIGINAL;
    const nonce = sodium.from_base64(n, b64);
    const cipher = sodium.from_base64(c, b64);
    if (nonce.length !== 24 || cipher.length < 4096 + 16 ||
        sodium.to_base64(nonce, b64) !== n || sodium.to_base64(cipher, b64) !== c) {
        throw new Error('Invalid manifest envelope');
    }
    const raw = sodium.crypto_secretbox_open_easy(cipher, nonce, key);
    if (!raw) throw new Error('Invalid manifest');
    return JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(raw));
}

// Mail can use a single frame of up to 32 MiB. File streams use 4 MiB.
export function decryptFrames(sodium, buffer, fk) {
    const bytes = buffer instanceof Uint8Array ? buffer : new Uint8Array(buffer);
    const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
    let offset = sodium.crypto_secretstream_xchacha20poly1305_HEADERBYTES;
    const state = sodium.crypto_secretstream_xchacha20poly1305_init_pull(bytes.subarray(0, offset), fk);
    const chunks = [];
    let size = 0;
    while (offset + 4 <= bytes.length) {
        const length = view.getUint32(offset, true);
        offset += 4;
        if (length < 17 || length > 32 * 1024 ** 2 + 17 || offset + length > bytes.length) throw new Error('Invalid frame length');
        const result = sodium.crypto_secretstream_xchacha20poly1305_pull(state, bytes.subarray(offset, offset + length));
        if (!result) throw new Error('decrypt failed');
        chunks.push(result.message);
        size += result.message.length;
        offset += length;
        if (result.tag === sodium.crypto_secretstream_xchacha20poly1305_TAG_FINAL) {
            // Buffered content may be unpadded or have a random Padmé trailer.
            if (bytes.length !== offset && bytes.length !== padmeSize(offset)) throw new Error('Invalid stream padding');
            const out = new Uint8Array(size);
            let pos = 0;
            for (const chunk of chunks) { out.set(chunk, pos); pos += chunk.length; }
            return out;
        }
        if (result.tag !== sodium.crypto_secretstream_xchacha20poly1305_TAG_MESSAGE) throw new Error('Invalid stream tag');
    }
    throw new Error('Missing final frame');
}
