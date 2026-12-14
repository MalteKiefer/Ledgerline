import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Vault } from '../vault.js';
import { wrapDevice } from '../shared/device-wrap.js';

function storage() {
    const values = new Map();
    return {
        getItem: name => values.get(name) ?? null,
        setItem: (name, value) => values.set(name, value),
        removeItem: name => values.delete(name),
    };
}

// Exercise real, non-extractable WebCrypto keys with a small IndexedDB adapter.
function memoryDb(keys) {
    return {
        open() {
            const request = { result: {
                close() {},
                transaction() {
                    const tx = { objectStore: () => ({
                        delete: name => keys.delete(name),
                        add: (value, name) => keys.set(name, value),
                        get(name) {
                            const read = { result: keys.get(name) };
                            queueMicrotask(() => { read.onsuccess(); tx.oncomplete(); });
                            return read;
                        },
                    }) };
                    return tx;
                },
            } };
            queueMicrotask(() => request.onsuccess());
            return request;
        },
    };
}

const key = new Uint8Array(32).fill(42);
let owner, version, keys;
beforeEach(async () => {
    keys = new Map();
    owner = 'login';
    version = 1;
    vi.stubGlobal('indexedDB', memoryDb(keys));
    vi.stubGlobal('localStorage', storage());
    vi.stubGlobal('sessionStorage', storage());
    vi.stubGlobal('document', { querySelector: name => ({ getAttribute: () => name.includes('owner') ? owner : 'user' }) });
    vi.stubGlobal('fetch', async () => ({ ok: true, json: async () => ({ configured: true, version }) }));
    await Vault.ready();
});
afterEach(() => {
    Vault.lock();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('vault session', () => {
    it('authenticates the login and version and never stores a raw tab key', async () => {
        await Vault._apply(key.slice(), false, version);
        expect(keys.get('device-v2').extractable).toBe(false);
        expect(sessionStorage.getItem('vault.vk')).toBeNull();
        expect(sessionStorage.getItem('vault.wrapped.v2')).not.toContain(JSON.stringify(Array.from(key)));
        Vault.vk = null;
        await Vault.boot();
        expect(Vault.vk).toEqual(key);
        Vault.vk = null;
        owner = 'other';
        await Vault.boot();
        expect(Vault.unlocked()).toBe(false);
        owner = 'login';
        version++;
        await Vault.boot();
        expect(Vault.unlocked()).toBe(false);
    });

    it.each([true, false])('does not renew an expired session on interaction (trusted %s)', async remember => {
        await Vault._apply(key.slice(), remember, version);
        const expires = Vault.expiresAt();
        vi.spyOn(Date, 'now').mockReturnValue(expires + 1);
        Vault.touch();
        expect(Vault.expired()).toBe(true);
        Vault.vk = null;
        await Vault.boot();
        expect(Vault.unlocked()).toBe(false);
    });

    it('honors a cross-tab lock even if the tab was suspended', async () => {
        await Vault._apply(key.slice(), true, version);
        const old = Vault.vk;
        localStorage.setItem(Vault.lockEvent, 'another-tab');
        expect(Vault.expired()).toBe(true);
        Vault.lock(false);
        expect(old).toEqual(new Uint8Array(32));
        await Vault.boot();
        expect(Vault.unlocked()).toBe(false);
    });

    it('drops legacy plaintext and aborts a pending unlock when locked', async () => {
        sessionStorage.setItem('vault.vk', 'old');
        await Vault.boot();
        expect(sessionStorage.getItem('vault.vk')).toBeNull();
        const pending = Vault._apply(key.slice(), false, version);
        Vault.beginLock();
        await expect(pending).rejects.toThrow();
        expect(Vault.unlocked()).toBe(false);
        expect(sessionStorage.getItem('vault.wrapped.v2')).toBeNull();
    });

    it('does not accept an encrypted record from another context', async () => {
        const wrapped = await wrapDevice(key, 'token:example');
        localStorage.setItem('vault.activeUntil', String(Date.now() + 1000));
        localStorage.setItem('vault.wrapped.v2', JSON.stringify({ ...wrapped, until: Date.now() + 1000 }));
        await Vault.boot();
        expect(Vault.unlocked()).toBe(false);
    });
});
