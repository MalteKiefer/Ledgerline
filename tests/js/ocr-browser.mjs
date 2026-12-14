// Bundle the real document code with Vite and serve only generated assets on
// loopback. The server never accepts uploads, even from its own origin.
import assert from 'node:assert/strict';
import { once } from 'node:events';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join, resolve, sep } from 'node:path';
import { chromium } from 'playwright-core';
import { jsPDF } from 'jspdf';
import { build } from 'vite';

const outDir = await mkdtemp(join(tmpdir(), 'ledgerline-ocr-'));
const assets = resolve('public/tesseract');
let browser, failure = 'missing';
const unexpected = [], requests = new Set();
const server = createServer(async (req, res) => {
    const path = req.url;
    requests.add(path);
    if (path === '/') {
        res.setHeader('Content-Security-Policy', "default-src 'self'; worker-src 'self'; connect-src 'self'; script-src 'self' 'unsafe-eval'; font-src 'self' data:; img-src 'self' data: blob:");
        res.setHeader('Content-Type', 'text/html');
        return res.end('<!doctype html><title>Local OCR test</title>');
    }
    const root = path.startsWith('/tesseract/') ? assets : outDir;
    const file = resolve(root, path.slice(root === assets ? '/tesseract/'.length : 1));
    if (req.method !== 'GET' || !file.startsWith(root + sep) || path.includes('?')) {
        unexpected.push(path);
        res.writeHead(403).end();
        return;
    }
    if (failure && path === '/tesseract/lang/eng.traineddata') {
        if (failure === 'missing') res.writeHead(503).end();
        else res.end('invalid content');
        return;
    }
    try {
        const data = await readFile(file);
        res.setHeader('Content-Type', /\.m?js$/.test(path) ? 'text/javascript' : path.endsWith('.wasm') ? 'application/wasm' : 'application/octet-stream');
        res.end(data);
    } catch {
        if (path !== '/favicon.ico') unexpected.push(path);
        res.writeHead(404).end();
    }
});

try {
    await build({
        configFile: false, publicDir: false, logLevel: 'error',
        build: {
            outDir, emptyOutDir: true,
            rolldownOptions: {
                input: resolve('resources/js/shared/doc-text.js'),
                preserveEntrySignatures: 'strict',
                output: { entryFileNames: 'documents.js' },
            },
        },
    });
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    const origin = 'http://127.0.0.1:' + server.address().port;
    browser = await chromium.launch({ channel: 'chrome', headless: true });
    const page = await browser.newPage({ serviceWorkers: 'block' });
    await page.route('**/*', (route) => {
        const req = route.request();
        if (new URL(req.url()).origin === origin && req.method() === 'GET') return route.continue();
        unexpected.push(req.url());
        return route.abort();
    });
    const errors = [];
    page.on('pageerror', (err) => errors.push(err.message));
    await page.goto(origin);
    const png = await page.evaluate(async () => {
        const canvas = document.createElement('canvas');
        canvas.width = 1200;
        canvas.height = 210;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = 'white';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.fillStyle = 'black';
        ctx.font = 'bold 62px Arial';
        ctx.fillText('RECHNUNG 734562', 60, 90);
        ctx.fillText('TOTAL 123.45 EUR', 60, 170);
        return canvas.toDataURL();
    });
    const recognize = () => page.evaluate(async (data) => {
        const { extractDocText } = await import('/documents.js');
        const image = Uint8Array.from(atob(data.split(',')[1]), c => c.charCodeAt(0));
        return extractDocText(image, 'image/png', 'local.png');
    }, png);
    await assert.rejects(recognize(), /Local OCR unavailable/);
    failure = 'corrupt';
    await assert.rejects(recognize(), /Local OCR unavailable/);
    failure = null;
    assert.match(await recognize(), /734562/);
    await assert.rejects(page.evaluate(async () => {
        const { extractDocText } = await import('/documents.js');
        try {
            await extractDocText(new Uint8Array([0, 1, 2]), 'application/pdf', 'broken.pdf');
        } catch (error) {
            throw new Error(error.message);
        }
    }), /Invalid PDF/i);
    const pdf = new jsPDF();
    pdf.text('Embedded invoice text', 15, 20);
    pdf.addPage();
    pdf.addImage(png, 'PNG', 10, 10, 190, 33);
    const result = await page.evaluate(async (data) => {
        const { extractDocText } = await import('/documents.js');
        return extractDocText(Uint8Array.from(atob(data), c => c.charCodeAt(0)), 'application/pdf', 'local.pdf');
    }, Buffer.from(pdf.output('arraybuffer')).toString('base64'));
    assert.match(result, /Embedded invoice text/);
    assert.match(result, /734562/);
    await assert.rejects(page.evaluate(async (data) => {
        const { extractDocText } = await import('/documents.js');
        const pending = extractDocText(Uint8Array.from(atob(data), c => c.charCodeAt(0)), 'application/pdf', 'local.pdf');
        window.dispatchEvent(new Event('ledgerline-vault-lock'));
        return pending;
    }, Buffer.from(pdf.output('arraybuffer')).toString('base64')), /Document processing cancelled/);
    assert.match(await recognize(), /734562/);
    for (const relative of ['worker.js', 'worker.min.js', 'lang/eng.traineddata', 'lang/deu.traineddata']) {
        assert(requests.has('/tesseract/' + relative), relative);
    }
    assert([...requests].some((url) => url.startsWith('/tesseract/core/')));
    assert.deepEqual(unexpected, []);
    assert.deepEqual(errors, []);
    console.log('Local OCR passed: missing and corrupted models, retry, PNG, malformed and mixed PDFs, worker restart, no external requests or uploads.');
} finally {
    await browser?.close();
    server.close();
    await rm(outDir, { recursive: true, force: true });
}
