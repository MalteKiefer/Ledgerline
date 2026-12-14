// Only the build may download CLIP. Verify both cached files and new downloads.
import { createHash } from 'node:crypto';
import { mkdir, readFile, rename, rm, writeFile } from 'node:fs/promises';
import { clipAssets } from '../resources/js/shared/clip-assets.js';

const dir = 'public/clip';
const model = 'https://huggingface.co/Xenova/clip-vit-base-patch32/resolve/6b7c523703ae26e39be4b03774966f8571c7f523/';
const licenses = {
    'LICENSE-CLIP.txt': ['https://raw.githubusercontent.com/openai/CLIP/d05afc436d78f1c48dc0dbf8e5980a9d471f35f6/LICENSE', '987e63b32f6c89ff5160e429458a872ff048e6860b590a3912e938f9da8f14db'],
    'LICENSE-onnxruntime.txt': ['https://raw.githubusercontent.com/microsoft/onnxruntime/v1.31.1/LICENSE', '2f07c72751aed99790b8a4869cf2311df85a860b22ded05fa22803587a48922c'],
};

async function download(url) {
    for (let attempt = 1; ; attempt++) {
        try {
            const response = await fetch(url, { signal: AbortSignal.timeout(180000) });
            if (!response.ok) throw new Error('HTTP ' + response.status);
            return Buffer.from(await response.arrayBuffer());
        } catch (error) {
            if (attempt === 3) throw new Error('CLIP asset unavailable: ' + url, { cause: error });
            await new Promise(resolve => setTimeout(resolve, attempt * 1500));
        }
    }
}

async function stage(name, url, expected) {
    const path = dir + '/' + name;
    const valid = bytes => createHash('sha256').update(bytes).digest('hex') === expected;
    if (url && await readFile(path).then(valid, () => false)) return;
    const bytes = url ? await download(url) : await readFile('node_modules/onnxruntime-web/dist/' + name);
    if (!valid(bytes)) throw new Error('Unexpected CLIP asset digest: ' + name);
    if (!url) return; // Vite emits the verified ORT binary with the worker.
    const tmp = path + '.' + process.pid;
    try {
        await writeFile(tmp, bytes, { flag: 'wx' });
        await rename(tmp, path);
    } finally {
        await rm(tmp, { force: true });
    }
}
await mkdir(dir, { recursive: true });
for (const [name, [url, hash]] of Object.entries(licenses)) await stage(name, url, hash);
for (const [name, hash] of Object.entries(clipAssets)) {
    const url = name.endsWith('.wasm') ? null : model + (name.endsWith('.onnx') ? 'onnx/' : '') + name;
    await stage(name, url, hash);
}
