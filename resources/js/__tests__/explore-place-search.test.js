import { afterEach, expect, it, vi } from 'vitest';
import explore from '../components/explore';

afterEach(() => vi.unstubAllGlobals());

it('keeps Enter, coordinates and map URLs local even with street tiles enabled', async () => {
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);
    const view = explore();
    Object.assign(view, { streetMap: true, state: 'ready', tracks: [{ name: 'Private trail', points: [{ lat: 1, lng: 2 }] }] });
    view.searchQuery = 'trail';
    await view.runSearch();
    expect(view.searchResults[0].display).toBe('Private trail');
    for (const q of ['48.1, 11.6', 'https://maps.app.goo.gl/private', 'https://example.test/secret']) {
        view.searchQuery = q;
        await view.searchPlace();
    }
    expect(fetch).not.toHaveBeenCalled();
});

it('sends only an explicitly requested place and uses valid points in longitude, latitude order', async () => {
    const point = coords => ({ geometry: { type: 'Point', coordinates: coords }, properties: { name: 'City Museum', city: 'München' } });
    const fetch = vi.fn().mockResolvedValue(Response.json({ features: [point([11, 48]), point([11, 200]), point([null, 48])] }));
    vi.stubGlobal('fetch', fetch);
    const view = explore();
    Object.assign(view, { state: 'ready', searchQuery: 'city museum munich', tracks: [{ name: 'Private' }] });
    await view.searchPlace();
    expect(fetch).toHaveBeenCalledWith('https://photon.komoot.io/api/?q=city+museum+munich&limit=5',
        expect.objectContaining({ credentials: 'omit', redirect: 'error', referrerPolicy: 'no-referrer', cache: 'no-store' }));
    expect(view.searchResults).toEqual([{ lat: 48, lng: 11, display: 'City Museum, München' }]);
    expect(view._placeRequest).toBeNull();
});

it('cancels the online lookup when the input changes and discards late results', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(Response.json({ features: [] })));
    const view = explore();
    Object.assign(view, { state: 'ready', searchQuery: 'Munich' });
    const pending = view.searchPlace();
    const signal = view._placeRequest.signal;
    view.resetSearch();
    await pending;
    expect(signal.aborted).toBe(true);
    expect(view.searchMsg).toBe('');
});
