// Collect a folder + all its descendant folders/files, re-rooting the root
// folder's parent to null (so the subtree stands alone in a new manifest).
// Pure — no Alpine/DOM — so it is unit-testable.
// Public link secrets belong to the owner, not to the new folder members.
function withoutShare(entry) {
    const copy = { ...entry };
    delete copy.share;
    return copy;
}

export function collectSubtree(folders, files, rootId) {
    const keepFolders = new Set([rootId]);
    let grew = true;
    while (grew) {
        grew = false;
        for (const f of folders) {
            if (keepFolders.has(f.parent ?? null) && ! keepFolders.has(f.id)) { keepFolders.add(f.id); grew = true; }
        }
    }
    const outFolders = folders.filter((f) => keepFolders.has(f.id))
        .map((f) => ({ ...withoutShare(f), parent: f.id === rootId ? null : (f.parent ?? null) }));
    const outFiles = files.filter((f) => keepFolders.has(f.folder ?? null)).map(withoutShare);
    return { folders: outFolders, files: outFiles };
}

export const ARCHIVE_MAX_BYTES = 128 * 1024 * 1024;
export const ARCHIVE_MAX_ENTRIES = 10000;

// Fail closed on ambiguous paths. Never silently replace a sibling on extraction.
export async function folderArchive(tree, read) {
    const files = tree.files.filter(f => !f.trashed);
    const limit = ARCHIVE_MAX_BYTES;
    if (files.length + tree.folders.length > ARCHIVE_MAX_ENTRIES || files.reduce((n, f) => n + f.size, 0) > limit) {
        throw new Error('archive limit');
    }
    const dirs = new Map(tree.folders.map(f => [f.id, f]));
    const paths = new Map([[null, '']]);
    const entries = Object.create(null);
    const used = new Set();
    function entry(parent, name) {
        if (!name || /[\\/:]|\p{Cc}|[. ]$/u.test(name)) throw new Error('Invalid path');
        const path = parent + name;
        const key = path.normalize().toLowerCase();
        if (path.length > 4096 || used.has(key)) throw new Error('Ambiguous path');
        used.add(key);
        return path;
    }
    function directory(id, depth = 0) {
        if (paths.has(id)) return paths.get(id);
        const dir = dirs.get(id);
        if (!dir || depth > 256) throw new Error('Invalid folder');
        const path = entry(directory(dir.parent, depth + 1), dir.name) + '/';
        entries[path] = new Uint8Array();
        paths.set(id, path);
        return path;
    }
    for (const dir of tree.folders) directory(dir.id);
    let total = 0;
    for (const file of files) {
        const path = entry(directory(file.folder), file.name);
        entries[path] = new Uint8Array(await read(file, limit - total));
        total += entries[path].length;
        if (total > limit) throw new Error('archive limit');
    }
    const { zip } = await import('fflate');
    return new Promise((resolve, reject) => zip(entries, { level: 0 }, (error, data) => error ? reject(error) : resolve(data)));
}
