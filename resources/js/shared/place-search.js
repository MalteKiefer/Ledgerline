import { classifySearch } from './geo-search';

export function canSearchPlace(input) {
    const q = input.trim();
    return q.length >= 2 && q.length <= 200 && !/[:/@#]/.test(q) && classifySearch(q)?.kind === 'geocode';
}

// Only called on explicit online search. Never add map bounds or photo metadata.
export async function searchPlaces(input, signal) {
    const q = input.trim();
    if (!canSearchPlace(q)) return [];
    const params = new URLSearchParams({ q, limit: '5' });
    const response = await fetch('https://photon.komoot.io/api/?' + params, {
        credentials: 'omit', referrerPolicy: 'no-referrer', redirect: 'error', cache: 'no-store',
        signal,
    });
    if (!response.ok) throw new Error('Place search unavailable');
    const { features } = await response.json();
    const results = [];
    for (const feature of features.slice(0, 5)) {
        if (feature?.geometry?.type !== 'Point' || !Array.isArray(feature.geometry.coordinates)) continue;
        const [lng, lat] = feature.geometry.coordinates;
        if (!Number.isFinite(lat) || Math.abs(lat) > 90 || !Number.isFinite(lng) || Math.abs(lng) > 180) continue;
        const { name, street, housenumber, city, country } = feature.properties || {};
        const parts = [name, street, housenumber, city, country].filter(s => typeof s === 'string' && s.trim());
        const display = [...new Set(parts)].join(', ').slice(0, 300);
        if (display) results.push({ display, lat, lng });
    }
    return results;
}
