import { classifySearch } from './geo-search';

// One fixed, bundled dataset for every viewport. Even an anonymous tile
// request would disclose the location of a selected photo or calendar event.
export function addCoordinateGrid(L, map) {
    const grid = L.gridLayer({ maxZoom: 19, attribution: 'Natural Earth' });
    let countries = [];
    grid.createTile = ({ x, y, z }) => {
        const node = document.createElement('canvas');
        const size = grid.getTileSize().x;
        const ratio = Math.min(window.devicePixelRatio || 1, 2);
        node.width = node.height = size * ratio;
        const ctx = node.getContext('2d');
        ctx.scale(ratio, ratio);
        ctx.fillStyle = '#d6e8f4';
        ctx.fillRect(0, 0, size, size);

        // These are overview outlines, not accurate enough for street zoom.
        // Keep the precise coordinate grid available for route editing.
        if (countries.length && z <= 9) {
            ctx.save();
            ctx.translate(-x * size, -y * size);
            drawCountries(ctx, countries, 2 ** z);
            ctx.restore();
        }
        if (!countries.length || z >= 7) {
            const corner = map.unproject(L.point(x, y).multiplyBy(size), z);
            const digits = Math.max(0, Math.ceil(z * Math.log10(2)) - 1);
            ctx.strokeStyle = '#64748b50';
            ctx.strokeRect(0, 0, size, size);
            ctx.fillStyle = '#475569';
            ctx.font = '12px monospace';
            ctx.fillText(corner.lat.toFixed(digits) + '°, ' + corner.lng.toFixed(digits) + '°', 6, 18);
        }
        return node;
    };
    grid.addTo(map);
    import('../vendor/natural-earth/countries.json').then(({ default: world }) => {
        if (!map.hasLayer(grid)) return;
        const project = ([lng, lat]) => map.project([lat, lng], 0);
        const names = new Intl.DisplayNames(document.documentElement.lang || 'en', { type: 'region' });
        countries = world.map(country => ({
            name: country.code === '-99' ? country.name : names.of(country.code),
            label: project(country.label),
            minScale: 2 ** country.minZoom,
            rings: country.rings.map(ring => ring.map(project)),
        }));
        grid.redraw();
    }).catch(() => { /* Keep the coordinate grid when the asset is unavailable. */ });
}

function drawCountries(ctx, countries, scale) {
    ctx.fillStyle = '#f6f5eb';
    ctx.strokeStyle = '#9bafad';
    ctx.lineWidth = 0.75;
    for (const country of countries) {
        ctx.beginPath();
        for (const [first, ...rest] of country.rings) {
            ctx.moveTo(first.x * scale, first.y * scale);
            for (const p of rest) ctx.lineTo(p.x * scale, p.y * scale);
            ctx.closePath();
        }
        ctx.fill('evenodd');
        ctx.stroke();
    }

    // Resolve collisions in world pixels so adjacent tiles agree on labels.
    const labels = [];
    ctx.font = '500 12px system-ui';
    ctx.textAlign = 'center';
    ctx.fillStyle = '#42566a';
    for (const country of countries) {
        if (scale < country.minScale) continue;
        const x = country.label.x * scale, y = country.label.y * scale;
        const radius = ctx.measureText(country.name).width / 2 + 5;
        if (labels.some(l => Math.abs(x - l.x) < radius + l.radius && Math.abs(y - l.y) < 17)) continue;
        labels.push({ x, y, radius });
        ctx.fillText(country.name, x, y);
    }
}

export function localCoordinates(query) {
    const result = classifySearch(query);
    if (result?.kind !== 'coords') return [];
    return [{ lat: result.lat, lng: result.lng, display: result.lat + ', ' + result.lng }];
}

// Keep a local layer under the street tiles for offline or failed requests.
export function addStreetMap(L, map, onError) {
    addCoordinateGrid(L, map);
    const layer = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19, updateWhenIdle: true, referrerPolicy: 'strict-origin', crossOrigin: 'anonymous',
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap contributors</a>',
    });
    if (onError) layer.on('tileerror', onError);
    layer.addTo(map);
}
