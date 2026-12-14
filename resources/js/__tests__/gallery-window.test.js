import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import gallery from '../components/gallery';
import { layoutDays, visibleDays } from '../shared/gallery-window';
import { fetchDecryptWorker } from '../shared/blob-io';

vi.mock('../shared/blob-io', async original => ({
    ...await original(), fetchDecryptWorker: vi.fn(),
}));

beforeEach(() => {
    vi.stubGlobal('window', { LLGalleryStore: { touch: vi.fn(), flush: vi.fn(async () => true) } });
    fetchDecryptWorker.mockResolvedValue(new Uint8Array(4));
});
afterEach(() => {
    vi.restoreAllMocks();
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

it('bounds a 100k photo day at both ends and after width changes', () => {
    const photos = Array.from({ length: 100000 }, (_, i) => i);
    for (const [width, columns, gap] of [[308, 3, 4], [1230, 6, 6]]) {
        const layout = layoutDays([{ label: 'today', photos }], width, columns, gap);
        const first = visibleDays(layout, -10, 450)[0];
        expect(first.header).toBe(true);
        expect(first.visible[0]).toBe(0);
        const last = visibleDays(layout, layout.height - 600, layout.height)[0];
        expect(last.header).toBe(false);
        expect(last.visible.length).toBeLessThan(30);
        expect(last.visible.at(-1)).toBe(99999);
        expect(last.visible[0] % columns).toBe(0);
        expect(last.photos).toBe(photos);
    }
});

it('keeps dates separate with partial rows, gaps and unlabeled search results', () => {
    const layout = layoutDays([{ label: 'a', photos: [1,2,3,4] }, { label: 'b', photos: [5] }], 308, 3, 4);
    expect(visibleDays(layout, 140, 320).map(g => [g.offset, g.header, g.visible]))
        .toEqual([[134, false, [4]], [258, true, [5]]]);
    expect(layoutDays([{ photos: [1] }], 308, 3, 4).height).toBe(100);
    expect(visibleDays(layout, 234, 258)).toEqual([]);
});

it('selects across hidden rows, respects search order and toggles entire days', () => {
    const page = gallery();
    const photos = Array.from({ length: 1000 }, (_, id) => ({ id: String(id) }));
    page.index.photos = photos;
    page.selectRange('1', '999');
    expect(page.selected).toHaveLength(999);
    page.toggleGroup(page.groupedPhotos[0]);
    expect(page.selected).toHaveLength(1000);
    page.toggleGroup(page.groupedPhotos[0]);
    expect(page.selected).toEqual([]);
    page.searchResults = [photos[800], photos[0], photos[23]];
    page.selectRange('23', '800');
    expect(page.selected).toEqual(['800', '0', '23']);
    page.selectAllVisible();
    expect(page.selected).toEqual([]);
});

it('revokes old thumbnails, skips recycled tiles and drops decryptions after lock', async () => {
    const page = gallery();
    page.state = 'ready';
    const revoke = vi.spyOn(URL, 'revokeObjectURL');
    const photo = id => ({ id, thumbRef: 'ref' + id });
    for (let i = 0; i < 193; i++) await page.thumbFor(photo(i));
    expect(page.thumbs[0]).toBeUndefined();
    expect(revoke).toHaveBeenCalledTimes(1);
    await page.thumbFor(photo(194), { isConnected: false });
    expect(fetchDecryptWorker).toHaveBeenCalledTimes(193);
    let finish;
    fetchDecryptWorker.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    const pending = page.thumbFor(photo(195));
    await Promise.resolve();
    page._revokeThumbs();
    finish(new Uint8Array(4));
    expect(await pending).toBe('');
    expect(page.thumbs).toEqual({});
});

it('checkpoints previews, skips completed items and resumes after interruption', async () => {
    const page = gallery();
    page.state = 'ready';
    page.refreshUsage = page.pairLivePhotos = vi.fn();
    page.index.photos = Array.from({ length: 20 }, (_, id) => ({ id }));
    page._processOne = vi.fn(async p => {
        if (p.id === 8) { page.state = 'locked'; throw new Error('locked'); }
        p.thumbRef = 'thumb' + p.id;
    });
    await page.runBacklog();
    expect(window.LLGalleryStore.flush).toHaveBeenCalledTimes(1);
    expect(page.index.photos[8].failed).toBeUndefined();
    page.state = 'ready';
    page._processOne = vi.fn(async p => { p.thumbRef = 'thumb' + p.id; });
    await page.runBacklog();
    expect(page._processOne).toHaveBeenCalledTimes(12);
    expect(window.LLGalleryStore.flush).toHaveBeenCalledTimes(3);
});

it('coalesces requests arriving during startup without losing an explicit face scan', async () => {
    const store = { touch: vi.fn(), flush: vi.fn().mockResolvedValue(true) };
    vi.stubGlobal('window', { LLGalleryStore: store });
    const page = gallery();
    page.state = 'ready';
    page.index.photos = [{ id: 'existing', created: '2026-01-01' }];
    let continueStartup;
    const backlog = new Promise(resolve => { continueStartup = resolve; });
    page.runBacklog = vi.fn().mockReturnValueOnce(backlog);
    page.scanFaces = vi.fn().mockResolvedValue(true);
    page.scanDuplicates = vi.fn().mockResolvedValue(true);
    const startup = page.runPipeline();
    await page.runAllJobs();
    expect(page.index.photos[0].scanPending.faces).toBe(true);
    continueStartup();
    await startup;
    expect(page.scanFaces).toHaveBeenCalledOnce();
    expect(page.scanDuplicates).toHaveBeenCalledOnce();
    expect(page.index.photos[0].scanPending).toBeUndefined();
});
