import { Buffer } from 'node:buffer';
import { afterEach, beforeAll, beforeEach, expect, it, vi } from 'vitest';
import { Vault } from '../vault';
import gallery from '../components/gallery';
import { needsMultipart, uploadEncryptedParts } from '../shared/multipart-upload';
import { padmeSize } from '../shared/padme';

const partSize = 8 * 1024 * 1024;
beforeAll(async () => { await Vault.ready(); });
beforeEach(() => {
    Vault.vk = crypto.getRandomValues(new Uint8Array(32));
    vi.stubGlobal('window', { Vault, LLGalleryStore: { newId: () => 'photo' } });
});
afterEach(() => {
    Vault.vk = null;
    vi.unstubAllGlobals();
});

function transport(fail = false) {
    const chunks = [];
    const post = vi.fn(async url => Response.json(url.endsWith('/init')
        ? { token: 'session', id: 'opaque', partSize } : { id: 'opaque' }));
    vi.stubGlobal('fetch', post);
    vi.stubGlobal('XMLHttpRequest', class {
        upload = {};
        open(method, url) { this.url = url; }
        setRequestHeader() {}
        send(data) {
            const chunk = data.get('chunk');
            chunks.push({ url: this.url, chunk });
            this.status = fail ? 503 : 200;
            this.responseText = JSON.stringify({ etag: 'part-' + data.get('part'), part: Number(data.get('part')) });
            this.upload.onprogress({ lengthComputable: true, loaded: chunk.size });
            this.onload();
        }
    });
    return { chunks, post };
}

it('uploads a gallery video in bounded encrypted parts with a large random pad and recovers the original', async () => {
    const { chunks, post } = transport();
    const bytes = new Uint8Array(partSize + 123);
    bytes[partSize - 1] = 92;
    const file = new File([bytes], 'private.mp4', { type: 'video/mp4' });
    const readWhole = vi.spyOn(file, 'arrayBuffer').mockRejectedValue(new Error('whole file read'));
    const page = Object.assign(gallery({ multipart: true, token: 'csrf', uploadUrl: '/gallery/upload' }), {
        _deriveOnDevice: vi.fn(), _save: vi.fn(), refreshUsage: vi.fn(), runPipeline: vi.fn(),
    });
    await page.upload([file]);
    expect(page.uploads[0]).toMatchObject({ state: 'done', progress: 100 });
    expect(readWhole).not.toHaveBeenCalled();
    const photo = page.index.photos[0];
    expect(photo).toMatchObject({ originalRef: 'opaque', media_type: 'video', name: file.name });
    const cipherSize = Vault.ciphertextSize(bytes.length);
    const size = padmeSize(cipherSize);
    expect(size - cipherSize).toBeGreaterThan(65536);
    expect(chunks.map(({ chunk }) => chunk.size)).toEqual([partSize, size - partSize]);
    for (const { url, chunk } of chunks) {
        expect(url).toBe('/gallery/upload/part');
        expect(chunk.name).toBe('chunk');
    }
    const ciphertext = await new Blob(chunks.map(c => c.chunk)).arrayBuffer();
    expect(Buffer.compare(Buffer.from(Vault.decryptFile(ciphertext, photo.originalKey)), Buffer.from(bytes))).toBe(0);
    expect(post.mock.calls.map(([url]) => url)).toEqual(['/gallery/upload/init', '/gallery/upload/complete']);
    expect(JSON.parse(post.mock.calls[0][1].body)).toEqual({ size });
    expect(JSON.parse(post.mock.calls[1][1].body)).toEqual({
        token: 'session', parts: [{ part: 1, etag: 'part-1' }, { part: 2, etag: 'part-2' }],
    });
});

it('preserves shared folder keys and accepts a missing progress entry for a paired clip', async () => {
    const { chunks } = transport();
    const key = crypto.getRandomValues(new Uint8Array(32));
    const file = new File(['secret'], 'clip.mov');
    expect(needsMultipart(file.size)).toBe(false);
    const { encFileKey } = await uploadEncryptedParts(file, null, '/vaults/folder/blobs/upload', 'csrf', key);
    const ciphertext = await chunks[0].chunk.arrayBuffer();
    expect(new TextDecoder().decode(Vault.decryptFileWith(ciphertext, encFileKey, key))).toBe('secret');
    expect(() => Vault.decryptFile(ciphertext, encFileKey)).toThrow();
});

it('aborts on a failed part without completing or sending a plaintext fallback', async () => {
    const { post } = transport(true);
    await expect(uploadEncryptedParts(new File(['secret'], 'clip.mov'), {}, '/gallery/upload', 'csrf')).rejects.toThrow('503');
    expect(post.mock.calls.map(([url]) => url)).toEqual(['/gallery/upload/init', '/gallery/upload/abort']);
    expect(JSON.parse(post.mock.calls[1][1].body)).toEqual({ token: 'session' });
});
