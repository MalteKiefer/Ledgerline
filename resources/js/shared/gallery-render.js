import { readHeifExif } from './heif';
import {
    differenceHash, scaleDownSize, readJpegExif,
    THUMB_WIDTH, MEDIUM_WIDTH, THUMB_QUALITY, MEDIUM_QUALITY,
} from './gallery-derive';

function surface(width, height) {
    if (typeof OffscreenCanvas === 'function') return new OffscreenCanvas(width, height);
    return Object.assign(document.createElement('canvas'), { width, height });
}

async function encode(bitmap, size, quality) {
    const { w, h } = scaleDownSize(bitmap.width, bitmap.height, size);
    const canvas = surface(w, h);
    canvas.getContext('2d').drawImage(bitmap, 0, 0, w, h);
    const blob = canvas.convertToBlob
        ? await canvas.convertToBlob({ type: 'image/webp', quality })
        : await new Promise(resolve => canvas.toBlob(resolve, 'image/webp', quality));
    return new Uint8Array(await blob.arrayBuffer());
}

export async function renderGallery({ bitmap, file, heif, jpeg }) {
    if (!bitmap) return readHeifExif(file);
    try {
        const ctx = surface(9, 8).getContext('2d');
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(bitmap, 0, 0, 9, 8);
        const phash = differenceHash(ctx.getImageData(0, 0, 9, 8).data);
        const thumb = await encode(bitmap, THUMB_WIDTH, THUMB_QUALITY);
        const medium = await encode(bitmap, MEDIUM_WIDTH, MEDIUM_QUALITY);
        let exif = { taken_at: null, lat: null, lon: null, camera: null };
        try {
            if (heif) exif = await readHeifExif(file);
            else if (jpeg) exif = readJpegExif(await file.slice(0, 1024 * 1024).arrayBuffer());
        } catch { /* Missing or malformed EXIF must not prevent preview creation. */ }
        return { phash, thumb, medium, exif };
    } finally { bitmap.close?.(); }
}
