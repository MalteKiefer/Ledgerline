// Work only from the last acknowledged root. A pending edit can already
// have replaced shard descriptors or removed photos from the live index.
export function galleryReconcile(store) {
    if (!store?.loaded || store.degraded || store.offline || !Array.isArray(store._base?.photos)
        || !Array.isArray(store._committedRefs) || !Number.isInteger(store.version)) return null;
    const refs = new Set(store._committedRefs);
    for (const p of store._base.photos) {
        for (const ref of [p.originalRef, p.thumbRef, p.mediumRef, p.motionRef, p.metaRef, ...(p.faceCropRefs || [])]) {
            if (ref) refs.add(ref);
        }
    }
    return { version: store.version, blobs: [...refs], allow_empty: 1 };
}
