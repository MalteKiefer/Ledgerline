import { afterEach, expect, it, vi } from 'vitest';
import gallery from '../components/gallery';

vi.mock('../shared/heif', () => ({
    isHeif: p => p.name.endsWith('.heic'),
    readHeifExif: async () => ({ lat: 48, lon: 11, camera: 'Phone', taken_at: '2024-06-01T10:00:00Z' }),
}));

afterEach(() => vi.unstubAllGlobals());

it('repairs missing fields without resetting user edits, annotations or unreadable metadata', async () => {
    const store = { touch: vi.fn(), flush: vi.fn(async () => true) };
    vi.stubGlobal('window', { LLGalleryStore: store });
    const view = gallery({}, { metadataResult: ':count/:skipped' });
    view.state = 'ready';
    const photo = id => ({ id, name: id + '.heic', originalRef: 'orig', motionRef: 'clip', thumbRef: 'thumb',
        metaRef: id, geoChecked: true, lat: null, lng: null, taken_at: '2026-01-01T00:00:00Z' });
    const edited = { ...photo('edited'), geoEdited: true, exifEdited: true };
    const missing = photo('missing');
    const damaged = photo('damaged');
    view.index.photos = [edited, missing, damaged];
    const previous = { faces: [{ manual: true }], exif: { lat: null, camera: null } };
    view._decryptBlob = async ref => {
        if (ref === 'damaged') throw new Error('Unreadable');
        return new TextEncoder().encode(JSON.stringify(previous));
    };
    view._encStore = vi.fn(async () => ({ id: 'new', key: 'key' }));
    await view.repairHeifMetadata();
    expect(view.metadataStatus).toBe('2/1');
    expect(view._encStore).toHaveBeenCalledTimes(2);
    expect(JSON.parse(new TextDecoder().decode(view._encStore.mock.calls[0][0])).faces).toEqual(previous.faces);
    expect(edited).toMatchObject({ lat: null, lng: null, taken_at: '2026-01-01T00:00:00Z' });
    expect(missing).toMatchObject({ lat: '48.000000', lng: '11.000000', camera: 'Phone',
        taken_at: '2024-06-01T10:00:00Z', originalRef: 'orig', motionRef: 'clip', thumbRef: 'thumb' });
    expect(damaged).toEqual(photo('damaged'));
    expect(store.flush).toHaveBeenCalledOnce();
});
