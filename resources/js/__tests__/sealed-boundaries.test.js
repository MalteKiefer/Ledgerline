import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Vault } from '../vault.js';
import { buildModuleStores, MODULE_BLANKS } from '../shared/module-store.js';
import { makeShardedStore } from '../shared/sharded-store.js';
import { apiRequest } from '../shared/api.js';
import calendar from '../components/calendar.js';

const marker = 'Private-customer-4789';
let root, blobs;

beforeEach(async () => {
    await Vault.ready();
    root = { version: 0, ciphertext: null };
    blobs = new Map();
    vi.stubGlobal('document', { querySelector: () => null });
    vi.stubGlobal('window', { Vault: { ...Vault, vk: crypto.getRandomValues(new Uint8Array(32)) } });
    vi.stubGlobal('fetch', vi.fn(async (url, opts = {}) => {
        expect(url).not.toContain(marker);
        if (opts.method === 'PUT') {
            expect(opts.body).not.toContain(marker);
            const { ciphertext, version } = JSON.parse(opts.body);
            root = { ciphertext, version: version + 1 };
            return Response.json({ version: root.version });
        }
        if (opts.method === 'POST') {
            const file = opts.body.get('file');
            expect(file.name).toBe('blob.enc');
            expect(await file.text()).not.toContain(marker);
            const id = crypto.randomUUID();
            blobs.set(id, file);
            return Response.json({ id });
        }
        if (url.includes('/raw/')) return new Response(blobs.get(url.split('/').pop()));
        return Response.json(root);
    }));
});

afterEach(() => vi.unstubAllGlobals());

it.each(Object.keys(MODULE_BLANKS))('round trips %s through the encrypted transport only', async name => {
    const store = buildModuleStores()[name];
    const data = await store.load();
    data.canary = marker;
    expect(await store.flush()).toBe(true);
    store.reset();
    expect(store.data).toBeNull();
    expect((await store.load()).canary).toBe(marker);
    await expect(buildModuleStores()[name === 'health' ? 'profile' : 'health'].load()).rejects.toThrow('scope');
});

it.each([['gallery', 'photos'], ['files', 'files'], ['contacts', 'contacts'], ['notes', 'notes'],
    ['passwords', 'secrets'], ['invoices', 'invoices']])('seals and reopens %s shards', async (name, recordKey) => {
    const store = makeShardedStore({ prefix: '/' + name, recordKey, collections: [] });
    const data = await store.load();
    data[recordKey].push({ id: crypto.randomUUID(), title: marker });
    expect(await store.flush()).toBe(true);
    expect(blobs.size).toBe(1);
    store.reset();
    expect((await store.load())[recordKey][0].title).toBe(marker);
    await expect(makeShardedStore({ prefix: '/other', recordKey, collections: [] }).load()).rejects.toThrow('scope');
});

it('does not repopulate the snapshot after locking during a save', async () => {
    for (const store of [buildModuleStores().health, makeShardedStore({ prefix: '/notes', recordKey: 'notes', collections: [] })]) {
        root = { version: 0, ciphertext: null };
        await store.load();
        fetch.mockImplementationOnce(async () => {
            store.reset();
            return Response.json({ version: 1 });
        });
        expect(await store.flush()).toBe(false);
        expect(store._base).toBeNull();
        expect(store.version).toBe(0);
    }
});

it('preserves ciphertext when moving files to a shared folder', async () => {
    const form = new FormData();
    form.append('file', new Blob(['sealed']), 'blob.enc');
    await apiRequest('POST', '/vaults/1/blobs/upload', form);
    expect(fetch.mock.calls[0][1].headers).not.toHaveProperty('Content-Type');
});

it('only sends distinct UTC minutes for opted in reminders', async () => {
    const c = calendar();
    c.state = 'ready';
    c._store = () => ({ version: 3, flush: async () => true });
    const start = new Date(Date.now() + 86400000).toISOString().slice(0, 16);
    c.events = [1, 2].map(id => ({ id, start, title: marker, reminders: [{ minutesBefore: 0 }] }));
    await c._syncReminders();
    expect(fetch).not.toHaveBeenCalled();
    c.settings.pushReminders = true;
    await c._syncReminders();
    expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ version: 3, reminders: [{ remind_at: new Date(start).toISOString() }] });
    await c.togglePushReminders();
    expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ version: 3, reminders: [] });
});

it('does not disclose reminder times if saving consent fails', async () => {
    const c = calendar();
    c.state = 'ready';
    c._store = () => ({ version: 3, flush: async () => false });
    await c.togglePushReminders();
    expect(c.settings.pushReminders).toBe(false);
    expect(c.pushError).toBe(true);
    expect(fetch).not.toHaveBeenCalled();
});
