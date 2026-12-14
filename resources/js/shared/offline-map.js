import { classifySearch } from './geo-search';

// Generate a coordinate grid in memory. Even an anonymous tile fetch would
// reveal the current viewport, including the location of a selected photo.
export function addCoordinateGrid(L, map) {
    const grid = L.gridLayer({ maxZoom: 19 });
    grid.createTile = ({ x, y, z }) => {
        const node = document.createElement('div');
        const corner = map.unproject(L.point(x, y).multiplyBy(grid.getTileSize().x), z);
        const digits = Math.max(0, Math.ceil(z * Math.log10(2)) - 1);
        node.textContent = corner.lat.toFixed(digits) + '°, ' + corner.lng.toFixed(digits) + '°';
        node.style.cssText = 'background:#eef2f6;color:#475569;border:1px solid #cbd5e1;padding:6px;font:12px monospace';
        return node;
    };
    grid.addTo(map);
}

export function localCoordinates(query) {
    const result = classifySearch(query);
    if (result?.kind !== 'coords') return [];
    return [{ lat: result.lat, lng: result.lng, display: result.lat + ', ' + result.lng }];
}
