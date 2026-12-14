import { afterEach, expect, it, vi } from 'vitest';
import { scanBreachList } from '../shared/breach-list';
import { makeShardedStore } from '../shared/sharded-store';
import { makeStore } from '../shared/module-store';
import calendar from '../components/calendar';
import privateAvatar from '../components/private-avatar';

afterEach(() => vi.unstubAllGlobals());

it('scans a local SHA1 list across stream boundaries without network access', async () => {
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);
    const hash = 'A'.repeat(40);
    const file = new Blob(['\n'.repeat(65520), hash, ':9\r\n', 'b'.repeat(40), ':6']);
    expect(await scanBreachList(file, new Set([hash]), () => true)).toEqual(new Map([[hash, 9]]));
    await expect(scanBreachList(file, new Set(), () => false)).rejects.toThrow('locked');
    await expect(scanBreachList(new Blob(['invalid']), new Set(), () => true)).rejects.toThrow();
    expect(fetch).not.toHaveBeenCalled();
});

it('refreshes a local calendar without fetching a feed or losing entries on invalid input', async () => {
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);
    vi.stubGlobal('window', { llToast: vi.fn() });
    const page = Object.assign(calendar({ icsError: 'invalid' }), { state: 'ready', _save: vi.fn() });
    const file = title => new File([['BEGIN:VCALENDAR', 'VERSION:2.0', 'BEGIN:VEVENT', 'UID:test',
        'DTSTART:20261214T130000Z', 'DTEND:20261214T140000Z', 'SUMMARY:' + title,
        'END:VEVENT', 'END:VCALENDAR'].join('\r\n')], 'private.ics');
    await page.addSubscription(file('First'));
    expect(page._subRaw[0].title).toBe('First');
    const feed = page.subscriptions[0];
    await page.addSubscription(file('Second'), feed);
    await page.addSubscription(new Blob(['invalid']), feed);
    expect(page.subscriptions).toHaveLength(1);
    expect(page._subRaw[0].title).toBe('Second');
    expect(window.llToast).toHaveBeenCalledWith('invalid');
    expect(fetch).not.toHaveBeenCalled();
});

it('clears private avatars on lock and rejects remote sources', async () => {
    const profile = makeStore('profile', () => ({ avatar: null }));
    vi.stubGlobal('window', { LLModuleStore: { profile }, Vault: { unlocked: () => true } });
    const avatar = privateAvatar();
    profile.loaded = true;
    profile.data = { avatar: 'https://example.test/secret' };
    await avatar.sync(true);
    expect(avatar.has).toBe(false);
    profile.data.avatar = 'data:image/jpeg;base64,QUJD';
    await avatar.sync(true);
    expect(avatar.has).toBe(true);
    await avatar.sync(false);
    expect(avatar.has).toBe(false);
    expect(profile.data).toBeNull();
});

it('never overwrites missing or invalid sealed roots as empty data', async () => {
    for (const store of [makeStore('profile', () => ({})), makeShardedStore({ prefix: '/notes', recordKey: 'notes', collections: [] })]) {
        const fetch = vi.fn().mockResolvedValueOnce(Response.json({ version: 3, ciphertext: null }));
        vi.stubGlobal('fetch', fetch);
        await expect(store.load()).rejects.toThrow();
        expect(await store.flush()).toBe(false);
        expect(fetch).toHaveBeenCalledTimes(1);
    }
});
