import { Buffer } from 'node:buffer';
import { webcrypto } from 'node:crypto';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { Vault, vaultCryptoPrimitives } from '../vault';
import { exportAccountArchive, importAccountArchive } from './account-transfer';
import { makeShardedStore } from './sharded-store';

const passphrase = 'portable private archive synthetic key';
const sourcePhoto = '12345678-1000-4000-8000-012345678901';
const sourceMeta = '12345678-1000-4000-8000-012345678902';
const sourceCrop = '12345678-1000-4000-8000-012345678903';

afterEach(() => {
    Vault.vk = null;
    vi.unstubAllGlobals();
});

describe('private account transfer', () => {
    it.each(['download', 'stream', 'multipart'])('authenticates a %s archive, rekeys crops and publishes versioned roots', async mode => {
        vi.stubGlobal('crypto', webcrypto);
        vi.stubGlobal('document', { querySelector: () => null });
        const primitives = await vaultCryptoPrimitives();
        const previous = Vault.vk = primitives.randomBytes(32);
        const destination = primitives.randomBytes(32);
        const progress = vi.fn();
        const guard = vi.fn();
        const wrap = (bytes, name) => Vault.encryptContent(bytes, { name, mime: 'application/octet-stream' });
        const wrapText = (text, name) => wrap(new TextEncoder().encode(text), name);
        const partSize = 8 * 1024 ** 2;
        const photoBytes = mode === 'multipart' ? new Uint8Array(partSize + 1).fill(65) : new TextEncoder().encode('photo bytes');
        const original = wrap(photoBytes, 'photo.jpg');
        const crop = wrapText('crop bytes', 'face.jpg');
        const metadata = wrapText(JSON.stringify({ faces: [{ cropRef: sourceCrop, cropKey: crop.encFileKey }] }), 'meta.enc');
        const data = {
            v: 3, photos: [{
                originalRef: sourcePhoto, originalKey: original.encFileKey,
                metaRef: sourceMeta, metaKey: metadata.encFileKey, faceCropRefs: [],
                share: { token: 'source public link' },
            }],
        };
        const galleryRoot = async root => Vault.openManifest(root.ciphertext).data;
        const prepareTransferRoot = async changed => ({ ciphertext: Vault.sealManifest({ scope: 'shard/gallery', data: changed }), refs: [] });
        vi.stubGlobal('window', {
            Vault,
            LLGalleryStore: { readTransferRoot: galleryRoot, prepareTransferRoot, assertTransferData: vi.fn() },
        });
        const source = {
            roots: {
                gallery: { version: 4, ciphertext: Vault.sealManifest({ scope: 'shard/gallery', data }) },
            },
            history: {
                gallery: [{
                    version: 2, saved_at: '2026-01-01T04:00:00Z',
                    ciphertext: Vault.sealManifest({ scope: 'shard/gallery', data }),
                }],
            },
            mail: 0, owned_spaces: 2,
        };
        const empty = { roots: {}, history: {}, mail: 0, owned_spaces: 0, limits: { multipart: true, compact_refs: mode === 'multipart' } };
        const stored = new Map([
            [sourcePhoto, original.blob], [sourceMeta, metadata.blob], [sourceCrop, crop.blob],
        ]);
        let next = 0;
        let payload = null;
        const parts = [];
        const multipartId = '98765432-2000-4000-8000-012345678901';
        const runPath = '/account/transfer/12345678-1000-4000-8000-012345678999';
        vi.stubGlobal('fetch', vi.fn(async (path, request) => {
            if (path === '/account/transfer/begin') {
                expect(JSON.parse(request.body).current_password).toBe('login password');
                return Response.json({ id: runPath.split('/').pop() });
            }
            if (path === runPath && request.method === 'POST') {
                payload = JSON.parse(request.body);
                throw new Error('Commit response was interrupted');
            }
            if (path === runPath) return Response.json({ state: 'completed', stores: 1, mail: 0 });
            if (path === '/account/transfer') return Response.json(Vault.vk === previous ? source : empty);
            if (path === runPath + '/multipart/gallery/begin') {
                expect(JSON.parse(request.body).size).toBe(original.blob.size);
                next++;
                return Response.json({ id: multipartId, part_size: partSize });
            }
            if (path.startsWith(runPath + '/multipart/' + multipartId + '/parts/')) {
                const part = Number(path.split('/').pop());
                parts.push(request.body.get('chunk'));
                return Response.json({ part, etag: 'part-' + part });
            }
            if (path === runPath + '/multipart/' + multipartId + '/complete') {
                expect(JSON.parse(request.body).parts).toEqual([{ part: 1, etag: 'part-1' }, { part: 2, etag: 'part-2' }]);
                expect(parts.map(part => part.size)).toEqual([partSize, original.blob.size - partSize]);
                stored.set(multipartId, new Blob(parts));
                return Response.json({ id: multipartId });
            }
            if (path === runPath + '/objects/gallery') {
                const id = '98765432-2000-4000-8000-01234567890' + ++next;
                stored.set(id, request.body.get('file'));
                return Response.json({ id });
            }
            if (path.startsWith('/gallery/raw/') || path.startsWith(runPath + '/objects/')) {
                return new Response(stored.get(path.split('/').pop()));
            }
            throw new Error('Unsupported request ' + path);
        }));
        const writes = [];
        const sink = mode === 'download' ? null : { write(bytes) { writes.push(bytes); } };
        const exported = await exportAccountArchive(passphrase, guard, progress, Vault, sink);
        const archive = sink ? new Blob(writes) : exported;
        expect(await archive.slice(0, 11).text()).toBe(sink ? 'LLACCOUNT2\n' : 'LLACCOUNT1\n');
        Vault.vk = destination;
        const offset = sink ? 45 : archive.size - 1;
        const corrupt = new Uint8Array(await archive.slice(offset, offset + 1).arrayBuffer());
        corrupt[0] ^= 1;
        const tampered = new Blob([archive.slice(0, offset), corrupt, archive.slice(offset + 1)]);
        await expect(importAccountArchive(tampered, passphrase, 'login password', guard, progress)).rejects.toThrow();
        expect(next).toBe(0);
        await expect(importAccountArchive(archive, passphrase, 'login password', guard, progress)).resolves.toBe(1);

        const gallery = payload.roots[0];
        expect(gallery.version).toBe(4);
        expect(gallery.history.map(row => row.version)).toEqual([2]);
        const historical = Vault.openManifest(gallery.history[0].ciphertext).data.photos[0];
        const photo = Vault.openManifest(gallery.ciphertext).data.photos[0];
        expect(historical.originalRef).toBe(photo.originalRef);
        expect(Vault.unwrapContentKeyWith(historical.originalKey, destination))
            .toEqual(Vault.unwrapContentKeyWith(photo.originalKey, destination));
        expect(photo.share).toBeUndefined();
        expect(photo.originalRef).not.toBe(sourcePhoto);
        const decryptBytes = async (id, key) => Vault.decryptFileWith(await stored.get(id).arrayBuffer(), key, destination);
        const decrypt = async (id, key) => new TextDecoder().decode(await decryptBytes(id, key));
        expect(Buffer.from(await decryptBytes(photo.originalRef, photo.originalKey)).equals(Buffer.from(photoBytes))).toBe(true);
        const { faces } = JSON.parse(await decrypt(photo.metaRef, photo.metaKey));
        expect(photo.faceCropRefs).toEqual([faces[0].cropRef]);
        expect(await decrypt(faces[0].cropRef, faces[0].cropKey)).toBe('crop bytes');
        expect(() => Vault.unwrapContentKeyWith(photo.originalKey, previous)).toThrow();
        expect(payload.refs[0].ids).toEqual(expect.arrayContaining([photo.originalRef, photo.metaRef, faces[0].cropRef]));
        for (const version of [gallery, ...gallery.history]) {
            expect(version.refs).toEqual(mode === 'multipart' ? expect.arrayContaining([0, 1, 2]) : [{
                module: 'gallery', ids: expect.arrayContaining([photo.originalRef, photo.metaRef, faces[0].cropRef]),
            }]);
        }
        expect(next).toBe(3);
    });

    it('rejects unknown shard pointers and portable collections before transferring data', async () => {
        vi.stubGlobal('window', {
            Vault: {
                openManifest: () => ({ scope: 'shard/notes', data: {
                    v: 3, shardBits: 0, shards: [], newClientCollectionRef: sourcePhoto,
                } }),
            },
        });
        const store = makeShardedStore({ prefix: '/notes', recordKey: 'notes', collections: [] });
        await expect(store.readTransferRoot({ version: 1, ciphertext: 'sealed' })).rejects.toThrow('Unsupported pointer');
        const stage = vi.fn();
        await expect(store.prepareTransferRoot({ v: 3, notes: [], newClientCollection: [] }, vi.fn(), stage))
            .rejects.toThrow('Unsupported collection');
        expect(stage).not.toHaveBeenCalled();
    });

});
