// One private client per unlocked gallery. Only model weights can be HTTP cached.
// Keep embeddings out of Alpine, gallery records and persistent device storage.
export function createClipSearch() {
    const cache = new Map();
    let worker;
    let pending;
    let active;

    function stop() {
        if (worker) {
            worker.onmessage = worker.onerror = worker.onmessageerror = null;
            worker.terminate();
        }
        worker = null;
        pending?.(new DOMException('Search stopped', 'AbortError'));
        pending = null;
    }

    function cancel() {
        active = null;
        if (pending) stop();
    }

    function project(input) {
        worker ??= new Worker(new URL('./clip-worker.js', import.meta.url), { type: 'module' });
        return new Promise((resolve, reject) => {
            pending = reject;
            const fail = () => {
                reject(new Error('Local CLIP search unavailable'));
                stop();
            };
            worker.onerror = worker.onmessageerror = fail;
            worker.onmessage = ({ data }) => {
                if (data?.failed) return fail();
                pending = null;
                resolve(data);
            };
            try { worker.postMessage(input); } catch { fail(); }
        });
    }

    async function search(query, photos, loadThumb, onProgress = () => {}) {
        cancel();
        const job = active = {};
        const check = () => {
            if (job !== active) throw new DOMException('Search stopped', 'AbortError');
        };
        const items = photos.filter(p => !p.trashed);
        const live = new Set(items.map(p => p.thumbRef));
        for (const key of cache.keys()) if (!live.has(key)) cache.delete(key);
        const ranked = [];
        let skipped = 0;
        onProgress(0, items.length);
        check();
        if (!items.length || !query.trim()) return { results: [], skipped: 0 };
        const text = await project(query.trim().slice(0, 1024));
        check();
        for (const photo of items) {
            check();
            const ref = photo.thumbRef;
            let vector = cache.get(ref);
            if (!vector && ref && photo.thumbKey) {
                let bytes;
                try { bytes = await loadThumb(photo); } catch { /* report individual unreadable thumbnails */ }
                check();
                if (bytes) {
                    vector = await project(new Blob([bytes]));
                    check();
                    if (vector) cache.set(ref, vector);
                }
            }
            if (vector) {
                const score = text.reduce((sum, value, i) => sum + value * vector[i], 0);
                ranked.push({ photo, score });
            } else {
                skipped++;
            }
            onProgress(ranked.length + skipped, items.length);
        }
        check();
        if (skipped && !ranked.length) throw new Error('No readable thumbnails');
        ranked.sort((a, b) => b.score - a.score);
        return { results: ranked.slice(0, 50).map(item => item.photo), skipped };
    }

    return { search, cancel, clear() { cancel(); stop(); cache.clear(); } };
}
