import { afterEach, expect, it, vi } from 'vitest';
import { ShareCrypto } from '../vault';
import { shareKeys, sealLabel, openShare } from '../shared/share-password';
import { localCoordinates } from '../shared/offline-map';
import fileShare from '../components/file-share';
import publicShare from '../components/public-share';

afterEach(() => vi.unstubAllGlobals());

it('keeps plain links readable and prevents silent password removal', async () => {
    const sk = await ShareCrypto.newKey();
    const keys = await shareKeys(sk, '');
    const sealed = await ShareCrypto.wrap(new TextEncoder().encode('{}'), sk);
    expect(sealLabel(sealed, keys)).toBe(sealed);
    expect((await openShare(sealed, sk)).manifest).toEqual({});
    await expect(shareKeys(sk, '', { hasPassword: true })).rejects.toThrow();
});

it.each([fileShare, publicShare])('unlocks a protected link entirely in the browser', async (component) => {
    const fragment = await ShareCrypto.newKey();
    const keys = await shareKeys(fragment, 'passphrase');
    const fileKey = new Uint8Array(32).fill(17);
    const wrapped = await ShareCrypto.wrap(fileKey, keys.protectedKey);
    const raw = new TextEncoder().encode(JSON.stringify({ wrapped }));
    const sealed = sealLabel(await ShareCrypto.wrap(raw, keys.protectedKey), keys);
    expect(await shareKeys(fragment, '', keys)).toEqual(keys);
    expect(sealed).not.toContain('passphrase');
    expect(sealed).not.toContain(fragment);
    await expect(openShare(sealed, await ShareCrypto.newKey(), 'passphrase')).rejects.toThrow();

    const fetch = vi.fn()
        .mockResolvedValueOnce(Response.json({ found: true }))
        .mockResolvedValueOnce(Response.json({ sealed }));
    vi.stubGlobal('fetch', fetch);
    vi.stubGlobal('location', { hash: '#s:' + fragment });
    const view = component({ metaUrl: '/meta', manifestUrl: '/manifest' });
    await view.init();
    expect(view.state).toBe('password');
    view.password = 'wrong';
    await view.unlock();
    expect(view.state).toBe('password');
    view.password = 'passphrase';
    await view.unlock();
    expect(view.state).toBe('ready');
    expect(await ShareCrypto.unwrap(view.manifest.wrapped, view.sk)).toEqual(fileKey);
    expect(fetch).toHaveBeenCalledTimes(2);
    expect(JSON.stringify(fetch.mock.calls)).not.toContain('passphrase');
});

it('parses map coordinates locally and never resolves remote links', () => {
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);
    expect(localCoordinates('48.2, 16.3')).toEqual([{ lat: 48.2, lng: 16.3, display: '48.2, 16.3' }]);
    expect(localCoordinates('https://maps.app.goo.gl/place')).toEqual([]);
    expect(localCoordinates('my address')).toEqual([]);
    expect(fetch).not.toHaveBeenCalled();
});
