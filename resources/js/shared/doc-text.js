// Documents stay in memory. An empty string means extraction worked but found
// no useful text. Operational failures reject so callers can retry safely.
import { ocrImage } from './ocr';

let generation = 0;
if (typeof window !== 'undefined') {
    const cancel = () => { generation++; };
    window.addEventListener('ledgerline-vault-lock', cancel);
    window.addEventListener('pagehide', cancel);
}
function checkSession(session) {
    if (session !== generation) throw new Error('Document processing cancelled');
}

const MAX_TEXT = 2_000_000;
const MAX_PIXELS = 16_000_000;
const MAX_SIDE = 8192;
const IMG_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff', 'avif'];

export async function withLocalPdf(bytes, process) {
    const session = generation;
    const pdfjs = await import('pdfjs-dist');
    pdfjs.GlobalWorkerOptions.workerSrc = (await import('pdfjs-dist/build/pdf.worker.min.mjs?url')).default;
    const root = new URL('/tesseract/pdfjs/', location.origin).href;
    checkSession(session);
    const task = pdfjs.getDocument({
        data: bytes.slice(0), isEvalSupported: false, stopAtErrors: true,
        cMapUrl: root + 'cmaps/', standardFontDataUrl: root + 'standard_fonts/',
        wasmUrl: root + 'wasm/', iccUrl: root + 'iccs/',
    });
    try {
        const doc = await task.promise;
        checkSession(session);
        const result = await process(doc);
        checkSession(session);
        return result;
    } finally {
        await task.destroy();
    }
}

function scaleFor(width, height) {
    if (! (width > 0 && height > 0 && Number.isFinite(width * height))) throw new Error('Invalid image dimensions');
    return Math.min(1, MAX_SIDE / Math.max(width, height), Math.sqrt(MAX_PIXELS / (width * height)));
}

export async function renderPdfPage(page, consume) {
    const { width, height } = page.getViewport({ scale: 2 });
    const viewport = page.getViewport({ scale: 2 * scaleFor(width, height) });
    const canvas = document.createElement('canvas');
    try {
        canvas.width = Math.ceil(viewport.width);
        canvas.height = Math.ceil(viewport.height);
        await page.render({ canvas, viewport }).promise;
        return await consume(canvas);
    } finally {
        canvas.width = canvas.height = 0;
    }
}

// Preserve lines for invoice parsing. A PDF may split one word into several
// glyph runs, so only insert spaces for real gaps between runs.
function textLayer(items) {
    let line = '', prev = null;
    for (const it of items) {
        if (typeof it.str !== 'string') continue;
        if (prev) {
            if (prev.hasEOL || Math.abs(prev.transform[5] - it.transform[5]) > 3) line += '\n';
            else {
                const gap = it.transform[4] - (prev.transform[4] + prev.width);
                const size = it.height || Math.abs(it.transform[3]) || 10;
                if (gap > size * 0.28 && ! /\s$/.test(prev.str) && ! /^\s/.test(it.str)) line += ' ';
            }
        }
        line += it.str;
        prev = it;
    }
    return line.trim();
}

async function pdfText(bytes, mode, maxPages) {
    const session = generation;
    return withLocalPdf(bytes, async (doc) => {
        if (doc.numPages > maxPages) throw new RangeError('PDF page limit exceeded');
        let out = '', scans = 0;
        for (let i = 1; i <= doc.numPages; i++) {
            checkSession(session);
            const page = await doc.getPage(i);
            try {
                let text = mode === 'ocr' ? '' : textLayer((await page.getTextContent()).items);
                if (mode !== 'text' && text.replace(/\s/g, '').length <= 8) {
                    if (++scans > 30) throw new RangeError('PDF scan limit exceeded');
                    checkSession(session);
                    const recognized = await renderPdfPage(page, canvas => {
                        checkSession(session);
                        return ocrImage(canvas);
                    });
                    text = recognized.trim() || text;
                }
                if (text) out += text + '\n';
                if (out.length > MAX_TEXT) throw new RangeError('Document text limit exceeded');
            } finally {
                page.cleanup();
            }
        }
        return out;
    });
}

export function extractPdfText(bytes, maxPages = 300) { return pdfText(bytes, 'text', maxPages); }
export function ocrPdf(bytes, maxPages = 30) { return pdfText(bytes, 'ocr', maxPages); }

async function imageText(bytes, mime, ext) {
    const blob = new Blob([bytes], { type: mime || 'image/png' });
    // TIFF needs Tesseract's native decoder. Other formats, including WebP
    // and AVIF, are decoded by the browser and normalized to a bounded canvas.
    if (['tif', 'tiff'].includes(ext) || mime === 'image/tiff') return ocrImage(blob);
    const session = generation;
    const image = await createImageBitmap(blob);
    const canvas = document.createElement('canvas');
    try {
        checkSession(session);
        const scale = scaleFor(image.width, image.height);
        canvas.width = Math.ceil(image.width * scale);
        canvas.height = Math.ceil(image.height * scale);
        const context = canvas.getContext('2d');
        context.fillStyle = 'white';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(image, 0, 0, canvas.width, canvas.height);
        return await ocrImage(canvas);
    } finally {
        image.close();
        canvas.width = canvas.height = 0;
    }
}

export async function extractDocText(bytes, mime, name) {
    const ext = ((name || '').split('.').pop() || '').toLowerCase();
    if (mime === 'application/pdf' || ext === 'pdf') return pdfText(bytes, 'auto', 300);
    if (/^image\//.test(mime || '') || IMG_EXT.includes(ext)) {
        const text = await imageText(bytes, mime, ext);
        return text.replace(/\s/g, '').length >= 12 ? text : '';
    }
    let text = new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    if (text.includes('\0')) throw new Error('Binary input is not searchable text');
    if (ext === 'html' || ext === 'htm' || /html/.test(mime || '')) text = text.replace(/<[^>]*>/g, ' ');
    return text.slice(0, MAX_TEXT);
}
