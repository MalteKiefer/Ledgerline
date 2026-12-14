export function isHeif(file) {
    return /^image\/hei[cf]$/i.test(file.type || file.mime) || /\.hei[cf]$/i.test(file.name);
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
    const { Exifr, fileParsers } = await import('exifr/dist/lite.esm.mjs');
    const reader = new Exifr({ tiff: true, exif: true, gps: true, reviveValues: false });
    await reader.read(file);
    // exifr 7.1.3 rejects ftyp boxes above 50 bytes. Modern Apple HEICs
    // use 52. Select the existing parser on this instance only, after
    // checking the primary brand and the following metadata box.
    const header = reader.file;
    const size = header.getUint32(0);
    if (size > 50 && size <= 4096 && size % 4 === 0 && size + 8 <= header.byteLength
        && header.getString(4, 8) === 'ftypheic' && header.getString(size + 4, 4) === 'meta'
        && header.getUint32(size) >= 12 && header.getUint32(size) <= (file.size ?? file.byteLength) - size) {
        const Heic = fileParsers.get('heic');
        reader.fileParser = new Heic(reader.options, header, reader.parsers);
        header.heic = true;
    }
    const data = await reader.parse();
    const raw = data?.DateTimeOriginal ?? data?.CreateDate;
    const offset = data?.DateTimeOriginal ? data.OffsetTimeOriginal : data?.OffsetTimeDigitized;
    const stamp = /^(\d{4}):(\d{2}):(\d{2}) (\d{2}:\d{2}:\d{2})$/.exec(raw);
    const zone = /^[+-]\d{2}:\d{2}$/.test(offset) ? offset : '';
    const date = stamp && new Date(`${stamp[1]}-${stamp[2]}-${stamp[3]}T${stamp[4]}${zone}`);
    const valid = Number.isFinite(data?.latitude) && Math.abs(data.latitude) <= 90
        && Number.isFinite(data?.longitude) && Math.abs(data.longitude) <= 180;
    return {
        taken_at: date instanceof Date && Number.isFinite(+date) ? date.toISOString() : null,
        lat: valid ? data.latitude : null,
        lon: valid ? data.longitude : null,
        camera: [data?.Make, data?.Model].filter(v => typeof v === 'string').join(' ').trim().slice(0, 256) || null,
    };
}
