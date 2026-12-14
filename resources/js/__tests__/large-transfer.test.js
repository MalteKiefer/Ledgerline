import process from 'node:process';
import { createHash } from 'node:crypto';
import { createReadStream, mkdtempSync, rmSync, appendFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Readable } from 'node:stream';
import { expect, it, vi } from 'vitest';
import { Vault } from '../vault';
import files from '../components/files';
import { uploadEncryptedParts } from '../shared/multipart-upload';

// Exercise the real framed cipher on both sides. A temporary file stands in
// for the S3 transport. Neither plaintext nor ciphertext is buffered in full.
it('streams an encrypted multipart round trip across frame and part boundaries', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'll-stream-'));
    const path = join(dir, 'opaque');
    const size = (process.env.LEDGERLINE_SCALE === '1' ? 2048 : 17) * 1024 ** 2 + 711;
    const input = createHash('sha256');
    const output = createHash('sha256');
    let consumed = 0, written = 0, parts = 0;
    try {
        await Vault.ready();
        Vault.vk = crypto.getRandomValues(new Uint8Array(32));
        vi.stubGlobal('window', { Vault });
        vi.stubGlobal('fetch', async url => {
            if (url.endsWith('/init')) return Response.json({ token: 'test', id: 'opaque', partSize: 8 * 1024 ** 2 });
            if (url.endsWith('/complete')) return Response.json({ id: 'opaque' });
            return new Response(Readable.toWeb(createReadStream(path)));
        });
        vi.stubGlobal('XMLHttpRequest', class {
            upload = {};
            open() {}
            setRequestHeader() {}
            async send(data) {
                try {
                    const part = Number(data.get('part'));
                    expect(part).toBe(++parts);
                    const chunk = data.get('chunk');
                    expect(chunk.size).toBeLessThanOrEqual(8 * 1024 ** 2);
                    appendFileSync(path, new Uint8Array(await chunk.arrayBuffer()), { mode: 0o600 });
                    this.status = 200;
                    this.responseText = JSON.stringify({ part, etag: String(part) });
                    this.onload();
                } catch { this.onabort(); }
            }
        });
        const source = {
            size,
            slice(start, end) {
                expect(start).toBe(consumed);
                expect(end - start).toBeLessThanOrEqual(4 * 1024 ** 2);
                const bytes = new Uint8Array(end - start).fill((start / (4 * 1024 ** 2)) % 251);
                input.update(bytes);
                consumed = end;
                return new Blob([bytes]);
            },
        };
        const { encFileKey } = await uploadEncryptedParts(source, {}, '/upload', 'test');
        const docs = Object.assign(files({ rawBase: '/files' }), { state: 'ready' });
        await docs._writeDecrypted({ size, blob: 'opaque', encFileKey }, {
            write(bytes) { output.update(bytes); written += bytes.length; },
            close() {}, abort() {},
        });
        expect(consumed).toBe(size);
        expect(written).toBe(size);
        expect(output.digest('hex')).toBe(input.digest('hex'));
        console.log('Verified plaintext bytes and encrypted parts:', size, parts);
    } finally {
        Vault.vk = null;
        vi.unstubAllGlobals();
        rmSync(dir, { recursive: true, force: true });
    }
}, 240000);
