// Tesseract has one mutable recognition engine. Serialize requests, release
// the worker on lock and never let a failed initialization poison later jobs.
let worker, idleTimer, cancel;
let queue = Promise.resolve();
let generation = 0;

function stop() {
    clearTimeout(idleTimer);
    cancel?.();
    worker?.terminate();
    worker = null;
}

function reset() {
    generation++;
    stop();
}
if (typeof window !== 'undefined') {
    window.addEventListener('ledgerline-vault-lock', reset);
    window.addEventListener('pagehide', reset);
}

async function recognize(input, session) {
    if (session !== generation) throw new Error('OCR cancelled');
    clearTimeout(idleTimer);
    let timer;
    // Tesseract 7 does not reject createWorker() for all language-loading
    // failures. Race the explicit error callback as well as a time limit.
    const failure = new Promise((_, reject) => {
        cancel = () => reject(new Error('Local OCR unavailable'));
        timer = setTimeout(cancel, 120_000);
    });
    try {
        if (! worker) {
            const { createWorker } = await Promise.race([import('tesseract.js'), failure]);
            if (session !== generation) throw new Error('OCR cancelled');
            const pending = createWorker(['eng', 'deu'], 1, {
                workerPath: '/tesseract/worker.js',
                corePath: '/tesseract/core',
                langPath: '/tesseract/lang',
                workerBlobURL: false,
                cacheMethod: 'none',
                gzip: false,
                errorHandler: cancel,
            });
            try {
                worker = await Promise.race([pending, failure]);
            } catch (error) {
                pending.then((late) => late.terminate(), () => {});
                throw error;
            }
        }
        const { data } = await Promise.race([worker.recognize(input), failure]);
        if (typeof data?.text !== 'string' || session !== generation) throw new Error('Invalid OCR result');
        idleTimer = setTimeout(stop, 60_000);
        return data.text;
    } catch (error) {
        stop();
        throw error;
    } finally {
        clearTimeout(timer);
        cancel = null;
    }
}

export function ocrImage(input) {
    // Strings are URLs to Tesseract. Only accept in-memory image data.
    if (! (input instanceof Blob || (typeof HTMLCanvasElement !== 'undefined' && input instanceof HTMLCanvasElement))) {
        return Promise.reject(new TypeError('Expected a local image'));
    }
    const session = generation;
    const job = queue.then(() => recognize(input, session));
    queue = job.catch(() => {});
    return job;
}
