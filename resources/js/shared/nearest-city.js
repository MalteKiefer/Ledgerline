import { haversineM } from './track-parse';

let rows;
const radius = 30000;

function coordinate(value) {
    if (typeof value === 'string' && value.trim()) return Number(value);
    return typeof value === 'number' ? value : NaN;
}

// Approximate nearest settlement, not a street address or an administrative
// boundary. Every lookup uses the same asset, independent of photo location.
export async function nearestCity(lat, lng, locale = 'en') {
    lat = coordinate(lat);
    lng = coordinate(lng);
    if (!(Math.abs(lat) <= 90 && Math.abs(lng) <= 180)) return '';
    rows ??= (await import('../vendor/geonames/cities.txt?raw')).default.trimEnd().split('\n');

    // Sorted by latitude in thousandths of a degree. Only parse the narrow
    // band that could contain a match. Haversine handles the date line.
    const band = radius / 110;
    let distance = radius, match;
    for (const row of rows) {
        const y = parseInt(row, 10);
        if (y < lat * 1000 - band) continue;
        if (y > lat * 1000 + band) break;
        const fields = row.split('|');
        const metres = haversineM(lat, lng, y / 1000, Number(fields[1]) / 1000);
        if (metres < distance) { distance = metres; match = fields; }
    }
    if (!match) return '';
    const language = locale.split('-')[0];
    const column = { de: 4, en: 5, ru: 6 }[language];
    const name = match[column] || match[3];
    const country = new Intl.DisplayNames(locale, { type: 'region' }).of(match[2]);
    return name === country ? name : name + ', ' + country;
}
