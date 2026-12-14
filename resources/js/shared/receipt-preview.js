// A blob opened in a tab or iframe runs on the app origin. Never trust an
// extension to make HTML or SVG safe, even if a receipt is named ".pdf".
export function receiptPreview(bytes, file) {
    const type = String(file.mime || '').toLowerCase();
    const mime = /^(?:application\/pdf|image\/(?:png|jpeg|gif|webp|bmp|avif))$/.test(type)
        ? type : 'application/octet-stream';
    return { url: URL.createObjectURL(new Blob([bytes], { type: mime })), mime, name: file.name || '' };
}
