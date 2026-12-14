import { afterEach, beforeAll, beforeEach, expect, it, vi } from 'vitest';
import { Vault } from '../vault';
import gallery from '../components/gallery';
import { clusterFaces } from '../shared/face-groups';
import { attachFaces, detectLocalFaces, FACE_MODEL, loadFaceModels } from '../shared/local-faces';

vi.mock('../shared/local-faces', async original => ({
    ...await original(), loadFaceModels: vi.fn(), detectLocalFaces: vi.fn(),
}));

const vector = x => [x, ...new Array(127).fill(0.1)];
const box = [0.2, 0.1, 0.3, 0.4];
const detected = { box, embedding: vector(0.12), crop: new Uint8Array([255, 216, 1, 2, 3]) };
const photo = id => ({ id, mediumRef: 'medium' + id, mediumKey: 'key' });
const face = (photoId, idx, n) => ({ emb: vector(n), meta: { photoId, idx } });

beforeAll(() => Vault.ready());
beforeEach(() => {
    Vault.vk = crypto.getRandomValues(new Uint8Array(32));
    vi.stubGlobal('window', { Vault, LLGalleryStore: {
        newId: () => 'person', touch: vi.fn(), flush: vi.fn(async () => true),
    } });
    vi.stubGlobal('fetch', vi.fn());
    detectLocalFaces.mockResolvedValue([detected]);
});
afterEach(() => {
    Vault.vk = null;
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

it('preserves manual faces, crop keys and other metadata when rescanning', async () => {
    const manual = { box, manual: true, cropRef: 'old', cropKey: 'secret' };
    const previous = { faces: [manual], exif: { camera: 'preserved' }, embedding: [7] };
    const save = vi.fn();
    const meta = await attachFaces(previous, [detected], save);
    expect(meta.faces).toHaveLength(1);
    expect(meta.faces[0]).toMatchObject({ ...manual, embedding: detected.embedding, faceModel: FACE_MODEL });
    expect(meta.exif).toEqual(previous.exif);
    expect(meta.embedding).toEqual([7]);
    expect(previous.faces[0].embedding).toBeUndefined();
    expect(save).not.toHaveBeenCalled();
});

it('groups across photos, excludes a second face in the same image and incompatible descriptors', () => {
    const faces = [face('a', 0, 0.1), face('a', 1, 0.18), face('b', 0, 0.12), face('c', 0, 1.4),
        { emb: Array(512).fill(0.1), meta: { photoId: 'legacy', idx: 0 } }];
    const groups = clusterFaces({ faces, seeds: [] });
    expect(groups).toHaveLength(1);
    expect(groups[0].faces).toEqual([faces[0].meta, faces[2].meta]);
    expect(groups[0].centroid[0]).toBeCloseTo(0.11);
});

it('scans archived images and video posters and only uploads encrypted padded crops and metadata', async () => {
    const page = gallery();
    page.state = 'ready';
    page.index.photos = [{ ...photo(1), archived: true }, { ...photo(2), media_type: 'video' }, { ...photo(3), trashed: true }];
    const blobs = new Map();
    page._uploadBlob = async blob => {
        expect(blob.name).toBe('blob.enc');
        const id = 'blob' + blobs.size;
        blobs.set(id, await blob.arrayBuffer());
        return id;
    };
    page._decryptBlob = vi.fn(async () => new Uint8Array([42]));
    await page.scanFaces();
    expect(page.facesFailed).toBe(false);
    expect(page.facesSkipped).toBe(0);
    expect(page.index.people).toHaveLength(1);
    expect(page.index.people[0].faces).toHaveLength(2);
    expect(page._decryptBlob.mock.calls.map(args => args[0])).toEqual(['medium1', 'medium2']);
    const first = page.index.photos[0];
    const meta = JSON.parse(new TextDecoder().decode(Vault.decryptFile(blobs.get(first.metaRef), first.metaKey)));
    expect(meta.faces[0].embedding).toEqual(detected.embedding);
    const crop = meta.faces[0];
    expect(Vault.decryptFile(blobs.get(crop.cropRef), crop.cropKey)).toEqual(detected.crop);
    expect(first.faceCropRefs).toEqual([crop.cropRef]);
    Object.assign(page.index.people[0], { name: 'Owner', contactId: 'link', pinned: true });
    await page.scanFaces();
    expect(detectLocalFaces).toHaveBeenCalledTimes(2);
    await page.smartRescan();
    expect(detectLocalFaces).toHaveBeenCalledTimes(4);
    expect(page.index.people[0]).toMatchObject({ id: 'person', name: 'Owner', contactId: 'link', pinned: true });
    expect(page.index.people[0].faces).toHaveLength(2);
    expect(blobs.size).toBe(6);
    expect(fetch).not.toHaveBeenCalled();
});

it('does not replace unreadable metadata or write after cancellation', async () => {
    const page = gallery();
    page.state = 'ready';
    const old = { ...photo(1), metaRef: 'missing' };
    page.index.photos = [old, photo(2)];
    page._decryptBlob = vi.fn(async ref => {
        if (ref === 'missing') throw new Error('unavailable');
        return new Uint8Array([1]);
    });
    page._encStore = vi.fn();
    detectLocalFaces.mockImplementationOnce(async () => { page.cancelFaces(); return [detected]; });
    await page.scanFaces();
    expect(old.metaRef).toBe('missing');
    expect(page.facesSkipped).toBe(1);
    expect(page.peopleScanning).toBe(false);
    expect(page._encStore).not.toHaveBeenCalled();
    expect(window.LLGalleryStore.touch).not.toHaveBeenCalled();
});

it('requires opt-in after uploads and reports unavailable local weights', async () => {
    const page = gallery();
    page.state = 'ready';
    page.runBacklog = page.scanDuplicates = vi.fn();
    page.index.photos = [photo(1)];
    await page.runPipeline();
    expect(loadFaceModels).not.toHaveBeenCalled();
    page.index.photos[0].scanPending = { id: 'persisted', faces: true, limit: 0 };
    loadFaceModels.mockRejectedValueOnce(new Error('offline'));
    await page.runPipeline();
    expect(page.facesFailed).toBe(true);
    expect(page.index.photos[0].scanPending.id).toBe('persisted');
    expect(page.peopleScanning).toBe(false);
    expect(fetch).not.toHaveBeenCalled();
});
