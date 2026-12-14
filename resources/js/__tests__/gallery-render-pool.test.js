import { afterEach, expect, it, vi } from 'vitest';
import { galleryRenderPool } from '../shared/gallery-render-pool';
import { renderGallery } from '../shared/gallery-render';

vi.mock('../shared/gallery-render', () => ({ renderGallery: vi.fn(async () => 'fallback') }));
afterEach(() => { vi.unstubAllGlobals(); vi.clearAllMocks(); });

it('reuses a worker and cancels both active and waiting jobs on lock', async () => {
    const workers = [];
    vi.stubGlobal('navigator', { hardwareConcurrency: 2 });
    vi.stubGlobal('Worker', class {
        constructor() { workers.push(this); }
        postMessage({ file }) { if (file === 'one') this.onmessage({ data: { lat: 1 } }); }
        terminate = vi.fn();
    });
    const pool = galleryRenderPool();
    expect(await pool.run({ file: 'one' })).toEqual({ lat: 1 });
    const jobs = Promise.allSettled([pool.run({ file: 'two' }), pool.run({ file: 'three' })]);
    await vi.waitFor(() => expect(workers[0].onmessage).toBeTypeOf('function'));
    pool.stop();
    expect((await jobs).map(job => job.status)).toEqual(['rejected', 'rejected']);
    expect(workers).toHaveLength(1);
    expect(workers[0].terminate).toHaveBeenCalledOnce();
    expect(renderGallery).not.toHaveBeenCalled();
});

it('decodes a detached bitmap again when worker encoding fails', async () => {
    vi.stubGlobal('ImageBitmap', class { width = 64; });
    vi.stubGlobal('OffscreenCanvas', class {});
    vi.stubGlobal('Worker', class {
        postMessage({ bitmap }, transfer) {
            if (transfer[0] === bitmap) bitmap.width = 0;
            this.onerror();
        }
        terminate() {}
    });
    const decode = vi.fn(async () => new ImageBitmap());
    expect(await galleryRenderPool().run({}, decode)).toBe('fallback');
    expect(decode).toHaveBeenCalledTimes(2);
    expect(renderGallery.mock.calls[0][0].bitmap.width).toBe(64);
});
