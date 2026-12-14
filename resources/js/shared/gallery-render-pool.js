import { adaptiveConcurrency, createLanePool } from './concurrency';
import { renderGallery } from './gallery-render';

// One job per worker. Only pixels and the image source cross this boundary.
// Keys, gallery records and upload credentials stay in the unlocked client.
export function galleryRenderPool() {
    const lane = createLanePool(adaptiveConcurrency(2));
    const idle = [];
    const running = new Map();
    let generation = 0;
    function stop() {
        generation++;
        for (const worker of idle.splice(0)) worker.terminate();
        for (const cancel of running.values()) cancel();
    }
    function run(task, decode) {
        const epoch = generation;
        return lane(async () => {
            if (epoch !== generation) throw new Error('Gallery closed');
            const bitmap = await decode?.();
            if (epoch !== generation || (decode && !bitmap)) {
                bitmap?.close?.();
                throw new Error('Image unavailable');
            }
            const input = { ...task, bitmap };
            if (typeof Worker !== 'function' || (bitmap && (typeof OffscreenCanvas !== 'function'
                || typeof ImageBitmap !== 'function' || !(bitmap instanceof ImageBitmap)))) return renderGallery(input);
            let worker, timer;
            try {
                worker = idle.pop() ?? new Worker(new URL('./gallery-render.worker.js', import.meta.url), { type: 'module' });
                const result = await new Promise((resolve, reject) => {
                    const fail = () => reject(new Error('Preview worker unavailable'));
                    running.set(worker, fail);
                    timer = setTimeout(fail, 60000);
                    worker.onmessage = ({ data }) => data ? resolve(data) : fail();
                    worker.onerror = worker.onmessageerror = fail;
                    worker.postMessage(input, bitmap ? [bitmap] : []);
                });
                if (epoch === generation) idle.push(worker);
                else worker.terminate();
                return result;
            } catch {
                worker?.terminate();
                if (epoch !== generation) throw new Error('Gallery closed');
                // A transferred bitmap is detached and must be decoded again.
                if (bitmap && !bitmap.width) input.bitmap = await decode();
                if (epoch !== generation || (decode && !input.bitmap)) {
                    input.bitmap?.close?.();
                    throw new Error('Image unavailable');
                }
                return renderGallery(input);
            } finally {
                if (worker) {
                    clearTimeout(timer);
                    worker.onmessage = worker.onerror = worker.onmessageerror = null;
                    running.delete(worker);
                }
            }
        });
    }
    return { run, stop };
}
