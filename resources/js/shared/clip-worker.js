import { Tokenizer } from '@huggingface/tokenizers';
import * as ort from 'onnxruntime-web/webgpu';
import wasmUrl from 'onnxruntime-web/ort-wasm-simd-threaded.asyncify.wasm?url';
import { clipAssets } from './clip-assets.js';

// No Hub, proxy worker or CDN at runtime. Integrity also catches a cached HTML
// fallback or a partially deployed model before parsing the ONNX graph.
async function asset(name, url = '/clip/' + name) {
    const hash = clipAssets[name].match(/../g).map(pair => parseInt(pair, 16));
    const response = await fetch(url, {
        integrity: 'sha256-' + btoa(String.fromCharCode(...hash)),
        mode: 'same-origin', credentials: 'omit', redirect: 'error',
    });
    if (!response.ok) throw new Error('CLIP asset unavailable');
    return response;
}

let tokenizer;
let gpu = !!navigator.gpu;
const sessions = {};

async function initialize() {
    ort.env.logLevel = 'error';
    ort.env.wasm.numThreads = 1;
    ort.env.wasm.proxy = false;
    ort.env.wasm.wasmBinary = await (await asset('ort-wasm-simd-threaded.asyncify.wasm', wasmUrl)).arrayBuffer();
    tokenizer = new Tokenizer(
        await (await asset('tokenizer.json')).json(),
        await (await asset('tokenizer_config.json')).json(),
    );
}

async function project(model, feeds, output) {
    if (!sessions[model]) {
        const bytes = await (await asset(model + '_model_quantized.onnx')).arrayBuffer();
        sessions[model] = await ort.InferenceSession.create(bytes, {
            logSeverityLevel: 3, executionProviders: gpu ? ['webgpu', 'wasm'] : ['wasm'],
        });
    }
    const result = await sessions[model].run(feeds, [output]);
    const v = result[output].data;
    const length = Math.hypot(...v);
    if (v.length !== 512 || !Number.isFinite(length) || !length) throw new Error('Invalid CLIP projection');
    return v.map(x => x / length);
}

async function embed(model, feeds, output) {
    try {
        return await project(model, feeds, output);
    } catch (error) {
        if (!gpu) throw error;
        // A browser exposing navigator.gpu may still refuse the adapter, fail
        // shader compilation or lose the device after the first projection.
        gpu = false;
        for (const key of Object.keys(sessions)) {
            await sessions[key].release().catch(() => {});
            delete sessions[key];
        }
        return project(model, feeds, output);
    }
}

function textInput(text) {
    const { ids } = tokenizer.encode(text);
    if (ids.length > 77) ids.splice(76, ids.length - 77); // preserve end-of-text
    const dims = [1, ids.length];
    return {
        input_ids: new ort.Tensor('int64', BigInt64Array.from(ids, BigInt), dims),
    };
}

// CLIP ViT-B/32 center crop, RGB normalization and channel-first layout.
function imageInput(image) {
    const canvas = new OffscreenCanvas(224, 224);
    const ctx = canvas.getContext('2d');
    const side = Math.min(image.width, image.height);
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(image, (image.width - side) / 2, (image.height - side) / 2, side, side, 0, 0, 224, 224);
    const { data } = ctx.getImageData(0, 0, 224, 224);
    const mean = [0.48145466, 0.4578275, 0.40821073];
    const std = [0.26862954, 0.26130258, 0.27577711];
    const area = 224 * 224;
    const values = new Float32Array(3 * area);
    for (let c = 0; c < 3; c++) {
        for (let i = 0; i < area; i++) values[c * area + i] = (data[4 * i + c] / 255 - mean[c]) / std[c];
    }
    return { pixel_values: new ort.Tensor('float32', values, [1, 3, 224, 224]) };
}

self.onmessage = async ({ data }) => {
    try {
        if (!tokenizer) await initialize();
        if (typeof data === 'string') {
            self.postMessage(await embed('text', textInput(data), 'text_embeds'));
        } else {
            const image = await createImageBitmap(data).catch(() => null);
            if (!image) return self.postMessage(null);
            try {
                self.postMessage(await embed('vision', imageInput(image), 'image_embeds'));
            } finally { image.close(); }
        }
    } catch {
        // Never forward model diagnostics containing input data.
        self.postMessage({ failed: true });
    }
};
