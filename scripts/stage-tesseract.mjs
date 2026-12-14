// Build exclusively from dependencies whose integrity npm ci checked against
// package-lock.json. No CDN fallback during the build or document processing.
import { createHash } from 'node:crypto';
import { copyFile, cp, mkdir, readFile, writeFile } from 'node:fs/promises';
import { gunzipSync } from 'node:zlib';

const root = 'public/tesseract';
const models = {
    deu: 'a1b72cc25753eac167edfef5af4448a8dc34973503a2265c34c84520f896eb03',
    eng: '5dc5d8d640a212c9d6184921ba103b186f50e0fed9ee716c53e6b312b400d747',
};
await mkdir(root + '/core', { recursive: true });
await mkdir(root + '/lang', { recursive: true });
await copyFile('node_modules/tesseract.js/dist/worker.min.js', root + '/worker.min.js');

// A classic worker runs from the app origin even during Vite development.
const worker = await readFile('resources/js/shared/ocr-worker.js', 'utf8');
await writeFile(root + '/worker.js', 'self.ocrModels = ' + JSON.stringify(models) + ';\n' + worker);

// Tesseract 7 uses the self-contained LSTM .wasm.js selected by the browser.
for (const variant of ['', '-simd', '-relaxedsimd']) {
    const file = 'tesseract-core' + variant + '-lstm.wasm.js';
    await copyFile('node_modules/tesseract.js-core/' + file, root + '/core/' + file);
}
for (const [lang, hash] of Object.entries(models)) {
    const model = gunzipSync(await readFile(`node_modules/@tesseract.js-data/${lang}/4.0.0_best_int/${lang}.traineddata.gz`));
    if (createHash('sha256').update(model).digest('hex') !== hash) throw new Error('Unexpected OCR model for ' + lang);
    await writeFile(root + '/lang/' + lang + '.traineddata', model);
}

// PDF.js also needs local character maps, fonts, image codecs and ICC profiles.
for (const dir of ['cmaps', 'standard_fonts', 'wasm', 'iccs']) {
    await cp('node_modules/pdfjs-dist/' + dir, root + '/pdfjs/' + dir, { recursive: true });
}
