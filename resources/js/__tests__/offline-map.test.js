import { afterEach, expect, it, vi } from 'vitest';
import { addCoordinateGrid } from '../shared/offline-map';

afterEach(() => vi.unstubAllGlobals());

it('draws countries and localized labels without requesting viewport data', async () => {
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);
    vi.stubGlobal('window', { devicePixelRatio: 1 });
    const ctx = {
        scale() {}, translate() {}, save() {}, restore() {}, fillRect() {}, strokeRect() {},
        beginPath() {}, moveTo() {}, lineTo() {}, closePath() {}, stroke() {},
        fill: vi.fn(), fillText: vi.fn(), measureText: text => ({ width: text.length * 6 }),
    };
    vi.stubGlobal('document', { documentElement: { lang: 'de' }, createElement: () => ({ getContext: () => ctx }) });
    const grid = { addTo() {}, getTileSize: () => ({ x: 256 }), redraw: vi.fn() };
    const map = {
        project: ([lat, lng]) => ({ x: (lng + 180) * 256 / 360, y: (90 - lat) * 256 / 180 }),
        hasLayer: layer => layer === grid,
        unproject: () => ({ lat: 51, lng: 11 }),
    };
    const L = { gridLayer: () => grid, point: () => ({ multiplyBy() {} }) };
    addCoordinateGrid(L, map);
    await vi.waitFor(() => expect(grid.redraw).toHaveBeenCalled());
    grid.createTile({ x: 33, y: 13, z: 6 });
    expect(ctx.fill).toHaveBeenCalledWith('evenodd');
    expect(ctx.fillText).toHaveBeenCalledWith('Deutschland', expect.any(Number), expect.any(Number));
    grid.createTile({ x: 4346, y: 2742, z: 13 });
    expect(ctx.fillText).toHaveBeenCalledWith('51.000°, 11.000°', 6, 18);
    expect(fetch).not.toHaveBeenCalled();
});
