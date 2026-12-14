import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Vault } from '../vault.js';
import { buildModuleStores } from '../shared/module-store.js';
import { makeShardedStore } from '../shared/sharded-store.js';

let owner, cache, remote, blobs;
const moduleStore = () => buildModuleStores().todos;
const shardStore = () => makeShardedStore({ prefix: '/notes', recordKey: 'notes', collections: [] });

beforeEach(async () => {
    owner = 'first';
    cache = new Map();
    blobs = new Map();
    remote = { version: 0, ciphertext: null };
    await Vault.ready();
    vi.stubGlobal('window', Object.assign(new EventTarget(), { Vault: { ...Vault, vk: crypto.getRandomValues(new Uint8Array(32)) } }));
    vi.stubGlobal('navigator', { onLine: true });
    vi.stubGlobal('document', { querySelector: () => ({ getAttribute: () => owner }) });
    vi.stubGlobal('indexedDB', { open() {
        const req = { result: { close() {}, transaction() {
            const tx = { objectStore: () => ({
                get(key) {
                    const read = {};
                    queueMicrotask(() => {
                        read.result = structuredClone(cache.get(key));
                        read.onsuccess?.();
                        tx.oncomplete();
                    });
                    return read;
                },
                put(value, key) { cache.set(key, structuredClone(value)); },
            }) };
            return tx;
        } } };
        queueMicrotask(() => req.onsuccess());
        return req;
    } });
    vi.stubGlobal('fetch', vi.fn(async (url, opts = {}) => {
        if (!navigator.onLine) throw new TypeError('offline');
        if (opts.method === 'POST') {
            const id = crypto.randomUUID();
            blobs.set(id, opts.body.get('file'));
            return Response.json({ id });
        }
        if (url.includes('/raw/')) return new Response(blobs.get(url.split('/').pop()));
        if (opts.method === 'PUT') {
            const { version, ciphertext } = JSON.parse(opts.body);
            if (version !== remote.version) return new Response(null, { status: 409 });
            remote = { version: version + 1, ciphertext };
        }
        return Response.json(remote);
    }));
});

afterEach(() => vi.unstubAllGlobals());

it.each([[moduleStore, 'todos'], [shardStore, 'notes']])('restores encrypted edits to %s and merges concurrent writes', async (create, field) => {
    const store = create();
    await store.load();
    navigator.onLine = false;
    store.data[field].push({ id: 'a', title: 'private title' });
    store.touch();
    await store._chain;
    expect(JSON.stringify([...cache])).not.toContain('private title');
    store.reset();
    const restored = create();
    expect((await restored.load())[field][0].title).toBe('private title');
    expect(restored.offline).toBe(true);
    navigator.onLine = true;
    const remoteTab = create();
    // Simulate another device that has no access to our local journal.
    const local = cache;
    cache = new Map();
    await remoteTab.load();
    remoteTab.data[field].push({ id: 'b' });
    expect(await remoteTab.flush()).toBe(true);
    cache = local;
    window.dispatchEvent(new Event('online'));
    await vi.waitFor(() => expect(remote.version).toBe(2));
    await restored._chain;
    expect([...cache.values()][0].pending).toEqual({});
    expect(restored.data[field].map(r => r.id).sort()).toEqual(['a', 'b']);
    restored.reset();
});

it('does not use the offline cache for authorization failures, a different owner or modified ciphertext', async () => {
    const store = moduleStore();
    await store.load();
    store.reset();
    fetch.mockResolvedValueOnce(new Response(null, { status: 403 }));
    await expect(store.load()).rejects.toThrow();
    navigator.onLine = false;
    owner = 'second';
    await expect(store.load()).rejects.toThrow();
    owner = 'first';
    [...cache.values()][0].snapshot += 'x';
    await expect(store.load()).rejects.toThrow();
    expect(store.loaded).toBe(false);
});

it('refreshes unchanged shards without a blob request and rejects incorrect hashes', async () => {
    const store = shardStore();
    await store.load();
    store.data.notes.push({ id: 'a' });
    await store.flush();
    fetch.mockClear();
    expect(await store.refresh()).toBe(true);
    expect(fetch).toHaveBeenCalledTimes(1);
    const root = window.Vault.openManifest(remote.ciphertext);
    root.data.shards[0].hash = 'bad';
    remote.ciphertext = window.Vault.sealManifest(root);
    store.reset();
    await expect(store.load()).rejects.toThrow('Invalid sealed shard');
});

it('keeps new edits from other tabs when a delayed acknowledgement arrives', async () => {
    const tabA = moduleStore();
    const tabB = moduleStore();
    await tabA.load();
    await tabB.load();
    navigator.onLine = false;
    for (const [tab, id] of [[tabA, 'a'], [tabB, 'b']]) {
        tab.data.todos.push({ id });
        tab.touch();
        await tab._chain;
    }
    navigator.onLine = true;
    expect(await tabA.flush()).toBe(true);
    expect(Object.keys([...cache.values()][0].pending)).toHaveLength(1);
    tabA.reset();
    tabB.reset();
    const reloaded = moduleStore();
    expect((await reloaded.load()).todos.map(t => t.id).sort()).toEqual(['a', 'b']);
    reloaded.reset();
});

it('journals a network outage before the offline event and cancels retry on lock', async () => {
    const store = moduleStore();
    await store.load();
    store.data.todos.push({ id: 'a', title: 'network pending' });
    store.touch();
    fetch.mockRejectedValueOnce(new TypeError('Network unavailable'));
    expect(await store.flush()).toBe(false);
    expect(store.offline).toBe(true);
    store.reset();
    window.dispatchEvent(new Event('online'));
    expect(fetch).toHaveBeenCalledTimes(2);
    navigator.onLine = false;
    expect((await store.load()).todos[0].title).toBe('network pending');
    store.reset();
});

it('does not reintroduce a deleted server record on a second conflict', async () => {
    const store = moduleStore();
    await store.load();
    store.data.todos.push({ id: 'local' });
    const advance = (version, todos) => {
        remote = {
            version,
            ciphertext: window.Vault.sealManifest({ scope: 'module/todos', data: { v: 3, todos, todoLists: [] } }),
        };
    };
    advance(1, [{ id: 'server' }]);
    store._afterRebase = () => advance(2, []);
    expect(await store.flush()).toBe(true);
    expect(store.data.todos).toEqual([{ id: 'local' }]);
});

it('seals a stable snapshot even if a record changes while hashing', async () => {
    const store = shardStore();
    await store.load();
    store.data.notes.push({ id: 'a', title: 'original' });
    const writing = store._doFlush();
    store.data.notes[0].title = 'mid-flight';
    expect(await writing).toBe(true);
    expect((await shardStore().load()).notes[0].title).toBe('original');
    expect(store.data.notes[0].title).toBe('mid-flight');
});

it('retries when the network returns before the server is reachable', async () => {
    const store = moduleStore();
    await store.load();
    navigator.onLine = false;
    store.data.todos.push({ id: 'a', title: 'pending' });
    store.touch();
    await store._chain;
    navigator.onLine = true;
    fetch.mockRejectedValueOnce(new TypeError('Network unavailable'));
    vi.useFakeTimers();
    try {
        window.dispatchEvent(new Event('online'));
        await vi.advanceTimersByTimeAsync(1);
        expect(remote.version).toBe(0);
        await vi.advanceTimersByTimeAsync(3000);
        await store._chain;
        expect(remote.version).toBe(1);
        expect([...cache.values()][0].pending).toEqual({});
    } finally {
        store.reset();
        vi.useRealTimers();
    }
});
