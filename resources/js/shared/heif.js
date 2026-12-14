export function isHeif(file) {
    return /^image\/hei[cf]$/i.test(file.type) || /\.hei[cf]$/i.test(file.name);
}

export async function decodeHeif(file) {
    const worker = new Worker(new URL('./heif-worker.js', import.meta.url), { type: 'module' });
    let timeout;
    try {
        return await new Promise(resolve => {
            timeout = setTimeout(() => resolve(null), 60000);
            worker.onerror = worker.onmessageerror = () => resolve(null);
            worker.onmessage = ({ data }) => resolve(data);
            worker.postMessage(file);
        });
    } finally {
        clearTimeout(timeout);
        worker.terminate();
    }
}

export async function readHeifExif(file) {
    const { parse } = await import('exifr/dist/lite.esm.mjs');
    const data = await parse(file, { tiff: true, exif: true, gps: true });
    const date = data?.DateTimeOriginal ?? data?.CreateDate;
    const valid = Number.isFinite(data?.latitude) && Math.abs(data.latitude) <= 90
        && Number.isFinite(data?.longitude) && Math.abs(data.longitude) <= 180;
    return {
        taken_at: date instanceof Date && Number.isFinite(+date) ? date.toISOString() : null,
        lat: valid ? data.latitude : null,
        lon: valid ? data.longitude : null,
        camera: [data?.Make, data?.Model].filter(v => typeof v === 'string').join(' ').trim().slice(0, 256) || null,
    };
}
