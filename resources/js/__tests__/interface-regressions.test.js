import { afterEach, expect, it, vi } from 'vitest';
import notes from '../components/notes';
import files from '../components/files';
import gallery from '../components/gallery';
import cropModal from '../components/crop-modal';
import explore from '../components/explore';

afterEach(() => vi.unstubAllGlobals());

it('commits note edits before switching, leaving the next timestamp intact', async () => {
    const view = notes();
    view._save = vi.fn();
    view.refreshPreview = vi.fn();
    view.notes = [{ id: 'a', title: 'A', updated: 'old' }, { id: 'b', title: 'B', updated: 'old' }];
    await view.open(view.notes[0]);
    view.current.title = 'New';
    view.save();
    await view.open(view.notes[1]);
    expect(view.notes[0].updated).not.toBe('old');
    expect(view.current.updated).toBe('old');
    expect(view._save).toHaveBeenCalledOnce();
});

it('searches beyond the initial window without reordering stored notes', () => {
    const view = notes();
    view.notes = Array.from({ length: 10_000 }, (_, i) => ({ id: i, title: 'Note ' + i, pinned: i === 9999 }));
    expect(view.filtered.slice(0, view.resultLimit)).toHaveLength(50);
    expect(view.filtered[0].id).toBe(9999);
    expect(view.notes[0].id).toBe(0);
    view.query = 'note 9999';
    expect(view.filtered).toEqual([view.notes.at(-1)]);
});

it('separates failed transfers in both minimized progress summaries', () => {
    for (const view of [files(), gallery()]) {
        view.uploads = Array.from({ length: 9 }, (_, i) => ({ state: i < 7 ? 'done' : 'error' }));
        expect(view.uploadErrorCount).toBe(2);
        expect(view.uploadsDone - view.uploadErrorCount).toBe(7);
    }
});

it('keeps the same crop in logical coordinates when the viewport shrinks', () => {
    const view = Object.assign(cropModal(), { natW: 600, natH: 300 });
    view._center();
    expect(view.imgStyle()).toBe('width:200%;height:100%;left:-50%;top:0%;');
    view.startDrag({ clientX: 0, clientY: 0, currentTarget: { getBoundingClientRect: () => ({ width: 240 }) } });
    view.onDrag({ clientX: 60, clientY: 0 });
    expect(view.tx).toBe(-75);
    expect(view.imgStyle()).toContain('left:-25%');
});

it('keeps map previews read only and photo controls named without a thumbnail', async () => {
    const view = gallery();
    view._mountLocMap = vi.fn();
    view._save = vi.fn();
    view.state = 'ready';
    const photo = { name: 'beach.jpg', caption: 'Beach', lat: '50', lng: '10' };
    expect(view.photoLabel(photo)).toBe('Beach');
    view.openLocPicker(photo, true);
    view.pickGeoResult({ lat: 10, lng: 11 });
    view.saveLoc();
    view.clearLoc();
    expect(view.loc.lat).toBe(50);
    expect(view._save).not.toHaveBeenCalled();
    expect(photo.lat).toBe('50');
});

it('keeps gallery coordinates local and aborts online requests on close', async () => {
    const fetch = vi.fn().mockResolvedValue(Response.json({ features: [] }));
    vi.stubGlobal('fetch', fetch);
    const view = gallery();
    view.state = 'ready';
    view.loc.open = true;
    view.geoQuery = '48.123, 10.321';
    view.geoSearch();
    expect(view.geoResults).toHaveLength(1);
    await view.searchGeoOnline();
    expect(fetch).not.toHaveBeenCalled();
    view.geoQuery = 'City Museum';
    view.geoSearch();
    expect(fetch).not.toHaveBeenCalled();
    const pending = view.searchGeoOnline();
    expect(fetch.mock.calls[0][0]).toBe('https://photon.komoot.io/api/?q=City+Museum&limit=5');
    const signal = fetch.mock.calls[0][1].signal;
    view.closeLocPicker();
    await pending;
    expect(signal.aborted).toBe(true);
    expect(view.geoSearched).toBe(false);
});

it('disables map flights when reduced motion is requested', () => {
    vi.stubGlobal('matchMedia', () => ({ matches: true }));
    const view = explore();
    view._mapReady = true;
    view._map = { flyTo: vi.fn(), getZoom: () => 10 };
    view._L = { marker: () => ({ addTo: () => ({ bindPopup: () => ({ openPopup: () => ({}) }) }) }) };
    view._goToPlace(50, 10);
    expect(view._map.flyTo).toHaveBeenCalledWith([50, 10], 14, expect.objectContaining({ animate: false }));
});
