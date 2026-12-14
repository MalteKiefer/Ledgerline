import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createClipSearch } from './clip-search.js';

const photos = [{ thumbRef: 'one', thumbKey: 'secret' }];
let worker;

beforeEach(() => {
    vi.stubGlobal('Worker', class {
        constructor() { worker = this; }
        terminate = vi.fn();
        postMessage = vi.fn(() => queueMicrotask(() => this.onmessage?.({ data: new Float32Array([1, 0]) })));
    });
});

afterEach(() => vi.unstubAllGlobals());

it('aborts pending inference on lock and never requests a thumbnail afterwards', async () => {
    const clip = createClipSearch();
    const load = vi.fn();
    const pending = clip.search('tree', photos, load);
    clip.clear();
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' });
    expect(worker.terminate).toHaveBeenCalledOnce();
    expect(load).not.toHaveBeenCalled();
});

it('does not project a thumbnail that arrived after cancellation', async () => {
    const clip = createClipSearch();
    await expect(clip.search('tree', photos, async () => {
        clip.cancel();
        return new Uint8Array(3);
    })).rejects.toMatchObject({ name: 'AbortError' });
    expect(worker.postMessage).toHaveBeenCalledTimes(1);
});

it('drops cached vectors on lock, ignores trash and never mutates gallery records', async () => {
    const clip = createClipSearch();
    const load = vi.fn(() => new Uint8Array(3));
    const list = [...photos, { thumbRef: 'trash', thumbKey: 'secret', trashed: true }];
    const snapshot = structuredClone(list);
    await clip.search('tree', list, load);
    await clip.search('sunset', list, load);
    expect(load).toHaveBeenCalledTimes(1);
    clip.clear();
    expect((await clip.search('sunset', list, load)).results).toEqual(photos);
    expect(load).toHaveBeenCalledTimes(2);
    expect(list).toEqual(snapshot);
});

it('reports a missing model or unreadable library rather than returning an empty match', async () => {
    const clip = createClipSearch();
    const pending = clip.search('tree', photos, vi.fn());
    worker.onmessage({ data: { failed: true } });
    await expect(pending).rejects.toThrow('unavailable');
    expect(worker.terminate).toHaveBeenCalledOnce();
    await expect(clip.search('tree', photos, async () => { throw new Error('not found'); }))
        .rejects.toThrow('No readable thumbnails');
});
