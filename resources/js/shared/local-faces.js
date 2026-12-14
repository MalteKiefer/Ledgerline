// The detector, landmark model and recognition weights ship with this app.
// Never pass a media URL to FaceAPI. It sees only a locally decoded canvas.
export const FACE_MODEL = 'face-api-resnet128-v1';
let loading;
export function loadFaceModels() {
    loading ??= (async () => {
        const api = await import('@vladmandic/face-api/dist/face-api.esm.js');
        // Avoid TF's automatic WASM lookup at the site root. Prefer WebGL
        // and keep a CPU fallback for browsers with acceleration disabled.
        let gpu = false;
        try { gpu = await api.tf.setBackend('webgl'); } catch { /* CPU below */ }
        if (!gpu) await api.tf.setBackend('cpu');
        await api.tf.ready();
        const nets = [api.nets.ssdMobilenetv1, api.nets.faceLandmark68TinyNet, api.nets.faceRecognitionNet];
        await Promise.all(nets.map(net => net.isLoaded ? null : net.loadFromUri('/face-models')));
        return api;
    })().catch(error => { loading = null; throw error; });
    return loading;
}

function canvas(width, height) {
    const out = document.createElement('canvas');
    out.width = width;
    out.height = height;
    return out;
}

async function crop(source, x, y, width, height) {
    const side = Math.min(Math.max(width, height) * 1.4, source.width, source.height);
    const left = Math.max(0, Math.min(source.width - side, x + width / 2 - side / 2));
    const top = Math.max(0, Math.min(source.height - side, y + height / 2 - side / 2));
    const tile = canvas(192, 192);
    tile.getContext('2d').drawImage(source, left, top, side, side, 0, 0, 192, 192);
    const blob = await new Promise(resolve => tile.toBlob(resolve, 'image/jpeg', 0.9));
    if (!blob) throw new Error('Face crop unavailable');
    return new Uint8Array(await blob.arrayBuffer());
}

export async function detectLocalFaces(bytes) {
    const api = await loadFaceModels();
    const image = new Image();
    image.src = URL.createObjectURL(new Blob([bytes]));
    let source;
    try {
        await image.decode();
        const scale = Math.min(1, 1600 / Math.max(image.naturalWidth, image.naturalHeight));
        source = canvas(Math.max(1, Math.round(image.naturalWidth * scale)), Math.max(1, Math.round(image.naturalHeight * scale)));
        source.getContext('2d').drawImage(image, 0, 0, source.width, source.height);
    } finally {
        URL.revokeObjectURL(image.src);
    }
    const options = new api.SsdMobilenetv1Options({ minConfidence: 0.65, maxResults: 32 });
    const results = await api.detectAllFaces(source, options).withFaceLandmarks(true).withFaceDescriptors();
    const faces = [];
    for (const { detection, descriptor } of results) {
        const b = detection.box;
        const x = Math.max(0, b.x), y = Math.max(0, b.y);
        const w = Math.min(source.width, b.x + b.width) - x, h = Math.min(source.height, b.y + b.height) - y;
        if (w < 16 || h < 16 || descriptor.length !== 128 || !descriptor.every(Number.isFinite)) continue;
        faces.push({
            box: [x / source.width, y / source.height, w / source.width, h / source.height],
            embedding: Array.from(descriptor),
            crop: await crop(source, x, y, w, h),
        });
    }
    return faces;
}

// Match normalized rectangles, retaining stable indices for existing people,
// manual tags and covers. A second run never replaces an existing crop key.
function overlap([x, y, w, h], [a, b, c, d]) {
    const dx = Math.max(0, Math.min(x + w, a + c) - Math.max(x, a));
    const dy = Math.max(0, Math.min(y + h, b + d) - Math.max(y, b));
    return dx * dy / Math.min(w * h, c * d);
}

export async function attachFaces(previous, detections, saveCrop) {
    const faces = [...(previous.faces || [])];
    const available = new Set(faces.keys());
    for (const { box, embedding, crop } of detections) {
        let match = -1, best = 0.55;
        for (const idx of available) {
            if (!Array.isArray(faces[idx].box)) continue;
            const score = overlap(faces[idx].box, box);
            if (score > best) { best = score; match = idx; }
        }
        const face = match >= 0 ? { ...faces[match] } : { box };
        if (!face.cropRef || !face.cropKey) {
            const saved = await saveCrop(crop);
            face.cropRef = saved.id;
            face.cropKey = saved.key;
        }
        face.embedding = embedding;
        face.faceModel = FACE_MODEL;
        if (match >= 0) { faces[match] = face; available.delete(match); }
        else faces.push(face);
    }
    return { ...previous, faces, faceModel: FACE_MODEL };
}
