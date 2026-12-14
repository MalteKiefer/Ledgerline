import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import files from '../components/files';
import { adaptiveConcurrency, createLanePool } from '../shared/concurrency';

let page;
beforeEach(() => {
    vi.stubGlobal('window', {
        LLFilesStore: { touch: vi.fn() },
        Vault: {
            ciphertextSize: n => n + 48,
            encryptFile: vi.fn(async () => ({ blob: new Blob(['cipher']), encFileKey: 'key' })),
        },
    });
    page = Object.assign(files({}, { uploadFailed: 'failed' }), {
        state: 'ready', refreshUsage: vi.fn(), _uploadOne: vi.fn().mockResolvedValue('new-blob'),
        _storeText: vi.fn().mockResolvedValue({ ref: 'text', key: 'secret' }),
    });
});
afterEach(() => vi.unstubAllGlobals());

it('bounds concurrent work and releases a lane after a failure', async () => {
    vi.stubGlobal('navigator', { hardwareConcurrency: 16, deviceMemory: 2 });
    expect(adaptiveConcurrency()).toBe(1);
    const run = createLanePool(1), events = [];
    await Promise.allSettled([
        run(async () => { await Promise.resolve(); events.push(1); throw new Error('test'); }),
        run(() => events.push(2)),
    ]);
    expect(events).toEqual([1, 2]);
});

it('retries only the failed entry in the original destination and preserves dropped read errors', async () => {
    page._uploadOne.mockRejectedValueOnce(new Error('offline'));
    await page.uploadItems([
        { file: new File(['abc'], 'first.bin'), path: 'first.bin' },
        { file: new File(['def'], 'second.bin'), path: 'second.bin' },
        { file: null, path: 'unreadable.bin' },
    ]);
    const retry = page.uploads.find(u => u.retry);
    expect(retry).toBeDefined();
    page.cwd = 'other';
    await retry.retry();
    expect(page.manifest.files.map(f => f.folder)).toEqual([null, null]);
    expect(page._uploadOne).toHaveBeenCalledTimes(3);
    expect(page.uploads.map(u => u.state)).toEqual(['done', 'done', 'error']);
});

it('indexes a local document without refetching and persists only its sealed text reference', async () => {
    vi.stubGlobal('fetch', vi.fn());
    await page.upload([new File(['local document'], 'receipt.txt')]);
    await vi.waitFor(() => expect(page._extracting).toBe(false));
    expect(fetch).not.toHaveBeenCalled();
    expect(page.manifest.files[0]).toMatchObject({ textRef: 'text', textKey: 'secret' });
    expect(JSON.stringify(page.manifest)).not.toContain('local document');
});

it('resumes pending jobs only for the matching current blob', async () => {
    const pending = { id: '1', name: 'doc.pdf', blob: 'b', textPending: 'b' };
    const stale = { ...pending, id: '2', blob: 'c' };
    window.LLFilesStore.data = { files: [pending, stale], fileFolders: [] };
    page._bootFilesStore = async () => true;
    page.reconcileBlobs = vi.fn();
    page._extractInto = vi.fn().mockResolvedValue(true);
    await page.load();
    await vi.waitFor(() => expect(page._extracting).toBe(false));
    expect(page._extractInto).toHaveBeenCalledTimes(1);
    expect(page._extractInto).toHaveBeenCalledWith(pending, null);
    expect(pending.textPending).toBeUndefined();
});

it('limits bulk selection to the current page and preserves explicit selections', () => {
    page.selected = ['file:1'];
    const rows = [{ kind: 'file', id: '2' }, { kind: 'folder', id: '2' }];
    page.togglePage({ target: { checked: true } }, rows);
    expect(page.selected).toEqual(['file:1', 'file:2', 'folder:2']);
    page.togglePage({ target: { checked: false } }, rows);
    expect(page.selected).toEqual(['file:1']);
});
