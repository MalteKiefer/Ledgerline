// Real worker + quantized model test. Run after node scripts/stage-clip.mjs.
import assert from 'node:assert/strict';
import { createReadStream } from 'node:fs';
import { createServer } from 'node:http';
import { chromium } from 'playwright-core';
import { build } from 'vite';
import { clipAssets } from '../../resources/js/shared/clip-assets.js';

const { output } = await build({
    configFile: false, publicDir: false,
    build: { write: false, rollupOptions: { input: 'resources/js/shared/clip-search.js', preserveEntrySignatures: 'strict' } },
});
const entry = output.find(asset => asset.isEntry).fileName;
const allowed = new Set(['/', '/favicon.ico', ...output.map(asset => '/' + asset.fileName),
    ...Object.keys(clipAssets).map(name => '/clip/' + name)]);
let forceWasm = false;
let wasmOverrideSent = false;
const server = createServer((req, res) => {
    res.setHeader('Content-Security-Policy', "default-src 'self'; worker-src 'self'; script-src 'self' 'wasm-unsafe-eval'");
    if (req.url === '/favicon.ico') return res.writeHead(204).end();
    if (req.url === '/') return res.end('<!doctype html><title>CLIP</title>');
    const asset = output.find(a => req.url === '/' + a.fileName);
    if (asset) {
        res.setHeader('Content-Type', req.url.endsWith('.wasm') ? 'application/wasm' : 'text/javascript');
        // Exercise the real WASM provider even when Chromium exposes WebGPU.
        if (forceWasm && asset.fileName.includes('clip-worker-')) {
            wasmOverrideSent = true;
            res.write("Object.defineProperty(navigator, 'gpu', {value: undefined});\n");
        }
        return res.end(asset.code ?? asset.source);
    }
    if (Object.keys(clipAssets).some(name => req.url === '/clip/' + name)) {
        return createReadStream('public' + req.url).on('error', () => res.writeHead(404).end()).pipe(res);
    }
    res.writeHead(404).end();
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = 'http://127.0.0.1:' + server.address().port;
async function run() {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    try {
        const page = await browser.newPage();
        const unexpected = [];
        page.context().on('request', req => {
            const url = new URL(req.url());
            if (url.origin !== origin || !allowed.has(url.pathname) || req.method() !== 'GET' || req.postData() || url.search) {
                unexpected.push(req.url());
            }
        });
        page.on('console', message => { if (message.type() === 'error') console.error(message.text().slice(0, 256)); });
        page.on('pageerror', console.error);
        await page.goto(origin);
        const hasGPU = await page.evaluate(() => !!navigator.gpu);
        const results = await page.evaluate(async entry => {
            const { createClipSearch } = await import('/' + entry);
            const search = createClipSearch();
            const photos = ['red', 'blue', 'green', 'bad'].map(thumbRef => ({ thumbRef, thumbKey: 'key' }));
            let calls = 0;
            const load = async photo => {
                calls++;
                if (photo.thumbRef === 'bad') return new Uint8Array(5);
                const canvas = new OffscreenCanvas(320, 256);
                const ctx = canvas.getContext('2d');
                ctx.fillStyle = photo.thumbRef;
                ctx.fillRect(0, 0, canvas.width, canvas.height);
                return (await canvas.convertToBlob({ type: 'image/jpeg' })).arrayBuffer();
            };
            try {
                const red = await search.search('solid red color', photos, load);
                const blue = await search.search('solid blue color', photos.slice(0, 3), load);
                return [red.results[0].thumbRef, blue.results[0].thumbRef, red.skipped, calls];
            } finally { search.clear(); }
        }, entry);
        assert.deepEqual(results, ['red', 'blue', 1, 4]);
        assert.deepEqual(unexpected, []);
        assert.equal(wasmOverrideSent, forceWasm);
        console.log(!forceWasm && hasGPU ? 'WebGPU enabled:' : 'WASM only:', 'CLIP ranked red and blue, reused embeddings and skipped an invalid thumbnail.');
    } finally { await browser.close(); }
}

try {
    await run();
    forceWasm = true;
    await run();
} finally { server.close(); }
