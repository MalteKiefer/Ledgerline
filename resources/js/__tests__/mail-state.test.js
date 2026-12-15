import { afterEach, expect, it, vi } from 'vitest';
import mailArchive from '../components/mail-archive';
import { buildModuleStores } from '../shared/module-store';

afterEach(() => vi.unstubAllGlobals());

async function archive() {
    const stores = buildModuleStores();
    const vault = { sealManifest: vi.fn(() => 'opaque'), openManifest: vi.fn() };
    vi.stubGlobal('document', { querySelector: () => null });
    vi.stubGlobal('window', { LLModuleStore: stores, Vault: vault, llToast: vi.fn() });
    const fetch = vi.fn().mockResolvedValueOnce(Response.json({ ciphertext: null, version: 0 }));
    vi.stubGlobal('fetch', fetch);
    const page = mailArchive({ seenFailed: 'write failed' });
    page.$store = { vault: { unlocked: false } };
    let lock;
    page.$watch = (read, fn) => {
        const before = read();
        page.$store.vault.unlocked = true;
        if (read() !== before) lock = fn;
        page.$store.vault.unlocked = false;
    };
    await page.init();
    page.$store.vault.unlocked = true;
    page.fetchLedger = async () => ({ next: null, rows: ['private-id', 'other-id'].map(id => ({
        id, folder: 'INBOX', seen: true, envelope: 'opaque', envelope_key: 'sealed',
    })) });
    page._decryptEnvelope = async () => ({ subject: 'private' });
    return { page, state: stores.mailstate, vault, fetch, lock };
}

it('ignores plaintext flags and sends only a versioned ciphertext to the mail state store', async () => {
    const { page, fetch, vault } = await archive();
    await page.load();
    expect(page.unreadCount).toBe(2);
    fetch.mockResolvedValueOnce(Response.json({ version: 1 })).mockResolvedValueOnce(Response.json({ version: 2 }));
    await page.setSeen(['private-id', 'other-id'], true);
    expect(page.unreadCount).toBe(0);
    await page.setSeen(['private-id'], false);
    expect(page.unreadCount).toBe(1);
    expect(vault.sealManifest).toHaveBeenLastCalledWith({
        scope: 'module/mailstate', data: { v: 3, read: [{ id: 'other-id' }] },
    });
    expect(fetch).toHaveBeenCalledTimes(3);
    for (const [url, options] of fetch.mock.calls) {
        expect(url).toBe('/store/mailstate');
        if (options.method === 'PUT') expect(JSON.parse(options.body)).toEqual({ ciphertext: 'opaque', version: expect.any(Number) });
    }
});

it('merges another device’s read messages on conflict and rolls back a failed write', async () => {
    const { page, state, fetch, vault } = await archive();
    await page.load();
    vault.openManifest.mockReturnValue({ scope: 'module/mailstate', data: { v: 3, read: [{ id: 'other-id' }] } });
    fetch.mockResolvedValueOnce(new Response(null, { status: 409 }))
        .mockResolvedValueOnce(Response.json({ ciphertext: 'remote', version: 1 }))
        .mockResolvedValueOnce(Response.json({ version: 2 }));
    await page.setSeen(['private-id'], true);
    expect(page.unreadCount).toBe(0);
    state.flush = async () => false;
    await page.setSeen(['private-id'], false);
    expect(page.unreadCount).toBe(0);
    expect(state.data.read).toHaveLength(2);
    expect(window.llToast).toHaveBeenCalledWith('write failed');
});

it('discards pending envelopes on lock and ignores late results even after unlocking', async () => {
    const { page, state, lock } = await archive();
    let resolve;
    const pending = new Promise(done => { resolve = done; });
    page._decryptEnvelope = async m => m.id === 'private-id' ? { subject: 'private' } : pending;
    const loading = page.load();
    await vi.waitFor(() => expect(page.progress).toBe(1));
    const rows = page._pendingRows;
    expect(rows.size).toBe(1);
    page.msg = { textBody: 'private' };
    page.fText = 'private';
    page.$store.vault.unlocked = false;
    lock(false);
    expect(state.loaded).toBe(false);
    expect(rows.size).toBe(0);
    expect(page.msg).toBeNull();
    expect(page.fText).toBe('');
    page.$store.vault.unlocked = true;
    resolve({ subject: 'private' });
    await loading;
    expect(page.cache).toEqual([]);
    expect(rows.size).toBe(0);
});
