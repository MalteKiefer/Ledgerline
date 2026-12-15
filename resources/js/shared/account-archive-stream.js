import { sha256 } from '@noble/hashes/sha2.js';
import { padmeSize } from './padme';

const framePrefixBytes = 4;
const tagBytes = 17;

async function consumeBytes(stream, maximum, guard, consume) {
    if (!stream?.getReader) throw new Error('Account blob stream is unavailable');
    const reader = stream.getReader();
    const hash = sha256.create();
    let size = 0;
    try {
        for (;;) {
            guard();
            const { value, done } = await reader.read();
            guard();
            if (done) return { size, digest: hash.digest() };
            size += value.byteLength;
            if (size > maximum) throw new Error('A blob exceeds the transfer limit');
            hash.update(value);
            await consume?.(value);
        }
    } catch (error) {
        try { await reader.cancel(); } catch { /* Preserve the original failure. */ }
        throw error;
    } finally {
        reader.releaseLock();
        hash.destroy();
    }
}

export async function accountStreamHash(stream, maximum, guard, crypto) {
    const { size, digest } = await consumeBytes(stream, maximum, guard);
    return { size, hash: crypto.b64(digest) };
}

// Verify the same framed encryption used by normal uploads. For ordinary
// objects keep just one authenticated frame. Only metadata and archived mail
// callers opt into collecting plaintext, with a separate bounded allocation.
export async function verifyAccountBlob(stream, blob, key, vault, guard, crypto, maximum, write, collect = false) {
    const decrypt = vault.beginDecryptWith(blob.wrap, key);
    const maxFrame = (blob.module === 'mail' ? 32 : 4) * 1024 ** 2 + tagBytes;
    let buffer = new Uint8Array(decrypt.headerLen), need = decrypt.headerLen, used = 0;
    let framed = decrypt.headerLen, started = false, final = false, plainSize = 0;
    const parts = [];
    try {
        const { size, digest } = await consumeBytes(stream, maximum, guard, async value => {
            for (let offset = 0; !final && offset < value.length;) {
                const count = Math.min(value.length - offset, need - used);
                buffer.set(value.subarray(offset, offset + count), used);
                used += count;
                offset += count;
                if (used < need) continue;
                used = 0;
                if (!started) {
                    decrypt.start(buffer.subarray(0, need));
                    started = true;
                    need = framePrefixBytes;
                } else if (need === framePrefixBytes) {
                    need = new DataView(buffer.buffer).getUint32(0, true);
                    if (need < tagBytes || need > maxFrame) throw new Error('Invalid account ciphertext frame length');
                    if (need > buffer.length) buffer = new Uint8Array(need);
                    framed += framePrefixBytes + need;
                } else {
                    const row = decrypt.pull(buffer.subarray(0, need));
                    if (collect) {
                        parts.push(row.message);
                        plainSize += row.message.length;
                    } else row.message.fill(0);
                    final = row.final;
                    need = framePrefixBytes;
                }
            }
            await write?.(value);
        });
        if (!final || (size !== framed && size !== padmeSize(framed))) throw new Error('Invalid account ciphertext stream');
        let plaintext;
        if (collect) {
            plaintext = new Uint8Array(plainSize);
            let offset = 0;
            for (const part of parts) {
                plaintext.set(part, offset);
                offset += part.length;
            }
        }
        return { size, hash: crypto.b64(digest), plaintext };
    } finally {
        decrypt.close();
        for (const part of parts) part.fill(0);
    }
}
