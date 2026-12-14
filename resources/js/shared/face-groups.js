// FaceAPI descriptors use Euclidean distance. Never compare them with vectors
// from a different model, or merge two detections from the same photograph.
export function clusterFaces({ faces, seeds }, progress = () => {}) {
    const key = face => face.photoId + ':' + face.idx;
    const valid = emb => Array.isArray(emb) && emb.length === 128 && emb.every(Number.isFinite);
    const vectors = new Map(faces.filter(f => valid(f.emb)).map(f => [key(f.meta), f.emb]));
    const placed = new Set();
    function addVector(group, emb) {
        const n = group.count++;
        if (!n) group.centroid = emb.slice();
        else for (let i = 0; i < 128; i++) group.centroid[i] += (emb[i] - group.centroid[i]) / (n + 1);
    }
    const groups = seeds.map(seed => {
        const group = { id: seed.id, count: 0, centroid: [], faces: seed.members.slice(), photos: new Set() };
        for (const member of seed.members) {
            const id = key(member);
            placed.add(id);
            group.photos.add(member.photoId);
            if (vectors.has(id)) addVector(group, vectors.get(id));
        }
        if (!group.count && valid(seed.centroid)) {
            group.centroid = seed.centroid.slice();
            group.count = group.faces.length;
        }
        return group;
    });
    let done = 0;
    for (const { emb, meta } of faces) {
        if ((++done & 127) === 0) progress(done, faces.length);
        const id = key(meta);
        if (placed.has(id) || !valid(emb)) continue;
        placed.add(id);
        let nearest, limit = 0.5 ** 2;
        for (const group of groups) {
            if (!group.count || group.photos.has(meta.photoId)) continue;
            let distance = 0;
            for (let i = 0; i < 128 && distance < limit; i++) distance += (emb[i] - group.centroid[i]) ** 2;
            if (distance < limit) { nearest = group; limit = distance; }
        }
        if (!nearest) {
            nearest = { id: null, count: 0, centroid: [], faces: [], photos: new Set() };
            groups.push(nearest);
        }
        addVector(nearest, emb);
        nearest.faces.push(meta);
        nearest.photos.add(meta.photoId);
    }
    return groups.filter(group => group.id || group.faces.length >= 2)
        .map(({ id, centroid, faces }) => ({ id, centroid, faces }));
}
