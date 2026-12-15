import gallery from '../components/gallery';
import { test, expect, vi, afterEach } from 'vitest';
import { galleryReconcile } from '../shared/gallery-reconcile';
import { sortTodos } from '../shared/dashboard-utils';
import dashboard from '../components/dashboard';

afterEach(() => vi.unstubAllGlobals());

test('cleanup uses only committed photo descriptors and rejects incomplete stores', async () => {
    const store = { loaded: true, version: 3, _base: { photos: [{ originalRef: 'a', faceCropRefs: ['b'] }] }, _committedRefs: ['c'], data: { photos: [] } };
    expect(galleryReconcile(store)).toEqual({ version: 3, blobs: ['c', 'a', 'b'], allow_empty: 1 });
    for (const flag of ['degraded', 'offline']) expect(galleryReconcile({ ...store, [flag]: true })).toBeNull();
    store._committedRefs = Array.from({ length: 100001 }, (_, i) => String(i));
    expect(galleryReconcile(store).blobs).toHaveLength(100003);
    vi.stubGlobal('window', { LLGalleryStore: store });
    vi.stubGlobal('fetch', vi.fn());
    const page = gallery();
    page.state = 'ready';
    await page._reconcileNow();
    expect(page.cleanupFailed).toBe(true);
    expect(fetch).not.toHaveBeenCalled();
});

test('trashed tasks never claim a dashboard slot', () => {
    const tasks = [{ trashed: true, due: '2021-01-02' }, ...Array.from({ length: 6 }, (_, id) => ({ id }))];
    expect(sortTodos(tasks, '2026-01-02')).toHaveLength(6);
    tasks[0].trashed = false;
    expect(sortTodos(tasks, '2026-01-02')[0]).toBe(tasks[0]);
});

test('a failed store is retried in isolation', async () => {
    const load = vi.fn().mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce({});
    vi.stubGlobal('window', { LLModuleStore: { invoices: { loaded: true }, todos: { loaded: true, data: { todos: [{ id: 'a' }] } } }, LLInvoicesStore: { load } });
    const page = dashboard();
    await Promise.all(['todos', 'invoices'].map(k => page.loadWidget(k)));
    expect(page.failed).toEqual({ invoices: true });
    expect(page.todos[0].id).toBe('a');
    await page.loadWidget('invoices');
    expect(page.failed).toEqual({});
});
