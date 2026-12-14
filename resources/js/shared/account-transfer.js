import { VaultShareCrypto, vaultCryptoPrimitives } from '../vault';
import { readRoot } from './store-scope';
import { mailTag } from './mail-import';
import { padBlob } from './padme';
import { jsonHeaders } from './api';

const encoder = new TextEncoder();
const decoder = new TextDecoder('utf-8', { fatal: true });
const magic = 'LLACCOUNT1\n';
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const maxHeader = 32 * 1024 * 1024;
const maxBlob = 128 * 1024 * 1024;
const maxBuffer = 256 * 1024 * 1024;
const kdfMemory = 64 * 1024 * 1024;
const kdfOps = 3;
const maxMail = 2000;
const maxObjects = 5000;

const sharded = {
    contacts: () => window.LLContactsStore,
    files: () => window.LLFilesStore,
    gallery: () => window.LLGalleryStore,
    invoices: () => window.LLInvoicesStore,
    notes: () => window.LLNotesStore,
    passwords: () => window.LLPasswordsStore,
};

const modules = new Set([
    'bookmarks', 'calendar', 'company', 'contacts', 'explore', 'health', 'invoices',
    'mailkeys', 'mailstate', 'notes', 'passwords', 'profile', 'sharing', 'todos',
]);

const specs = {
    contacts: [['avatarRef', 'avatarKey', 'contacts']],
    files: [['blob', 'encFileKey', 'files'], ['textRef', 'textKey', 'files'], ['embRef', 'embKey', 'files']],
    gallery: [
        ['originalRef', 'originalKey', 'gallery'], ['thumbRef', 'thumbKey', 'gallery'],
        ['mediumRef', 'mediumKey', 'gallery'], ['motionRef', 'motionKey', 'gallery'],
        ['metaRef', 'metaKey', 'gallery'], ['cropRef', 'cropKey', 'gallery'],
        ['contactAvatarRef', 'contactAvatarKey', 'contacts'],
    ],
    invoices: [['blob', 'key', 'invoices']],
    explore: [['rawBlobId', 'rawBlobKey', 'explore']],
};

function moduleName(store) {
    if (Object.hasOwn(sharded, store)) return store;
    if (store.startsWith('store:') && modules.has(store.slice(6))) return store.slice(6);
    throw new Error('Unknown store in account archive');
}

function collectionKey(module, id) { return module + '/' + id; }

function json(bytes) { return JSON.parse(decoder.decode(bytes)); }

function requireObject(value) {
    if (!value || Array.isArray(value) || typeof value !== 'object') throw new Error('Invalid account archive data');
}

function validatePassphrase(passphrase) {
    if (typeof passphrase !== 'string' || passphrase.length < 12 || passphrase.length > 4096) {
        throw new Error('Invalid transfer passphrase');
    }
}

async function download(path) {
    const response = await fetch(path, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
    if (!response.ok) throw new Error('Account transfer data is unavailable');
    return response.json();
}

/** Traverse the portable schema. Public links are agreements with their
 * recipients and are never copied. Content keys remain behind ciphertext. */
export function transferReferences(store, data, importing = false) {
    const module = moduleName(store);
    const bindings = [];
    const secondary = [];
    function visit(node, depth) {
        if (!node || typeof node !== 'object') return;
        if (depth > 80) throw new Error('Account data is too deeply nested');
        if (Array.isArray(node)) {
            for (const child of node) visit(child, depth + 1);
            return;
        }
        if (['files', 'gallery'].includes(module) && node.share && typeof node.share === 'object') {
            delete node.share;
        }
        for (const [ref, key, disk] of specs[module] ?? []) {
            if (node[ref] == null) {
                if (Object.hasOwn(node, ref) && node[key] != null) throw new Error('Stored blob reference is incomplete');
                continue;
            }
            if (typeof node[ref] !== 'string' || !uuid.test(node[ref]) || (importing ? node[key] !== null : typeof node[key] !== 'string')) {
                throw new Error('Stored blob reference is invalid');
            }
            bindings.push({ node, ref, key, disk, id: node[ref] });
        }
        if (module === 'gallery' && Array.isArray(node.faceCropRefs)) {
            for (const [index, raw] of node.faceCropRefs.entries()) {
                secondary.push({ node: node.faceCropRefs, ref: index, disk: 'gallery', id: raw });
            }
        }
        if (module === 'files' && typeof node.textPending === 'string' && uuid.test(node.textPending)) {
            secondary.push({ node, ref: 'textPending', disk: 'files', id: node.textPending });
        }
        if (module === 'mailstate' && Array.isArray(node.read)) {
            for (const seen of node.read) {
                if (!seen || typeof seen.id !== 'string' || !uuid.test(seen.id)) throw new Error('Invalid mail state');
                secondary.push({ node: seen, ref: 'id', disk: 'mail', id: seen.id });
            }
        }
        for (const value of Object.values(node)) visit(value, depth + 1);
    }
    visit(data, 0);
    return { bindings, secondary };
}

function rememberBlob(binding, blobs, key, vault) {
    const identity = collectionKey(binding.disk, binding.id);
    const raw = vault.unwrapContentKeyWith(binding.node[binding.key], vault.vk);
    const expected = blobs.get(identity);
    const metadata = binding.disk === 'gallery' && binding.ref === 'metaRef';
    try {
        if (expected) {
            const earlier = vault.unwrapContentKeyWith(expected.wrap, key);
            try {
                if (expected.metadata !== metadata || earlier.length !== raw.length || earlier.some((byte, i) => byte !== raw[i])) {
                    throw new Error('Conflicting uses for an account blob');
                }
            } finally { earlier.fill(0); }
        } else {
            blobs.set(identity, { module: binding.disk, id: binding.id, metadata, wrap: vault.sealContentKeyWith(raw, key) });
        }
    } finally { raw.fill(0); }
}

export function sameRootVersions(first, later) {
    return Object.keys(first).length === Object.keys(later).length
        && Object.entries(first).every(([name, root]) => root.version === later[name]?.version
            && root.ciphertext === later[name]?.ciphertext);
}

async function readRootData(name, snapshot, vault) {
    const module = moduleName(name);
    if (Object.hasOwn(sharded, name)) {
        const store = sharded[name]();
        return store.readTransferRoot(snapshot);
    }
    return readRoot('module/' + module, vault.openManifest(snapshot.ciphertext));
}

async function sha256(bytes, crypto) {
    return crypto.b64(new Uint8Array(await globalThis.crypto.subtle.digest('SHA-256', bytes)));
}

async function blobBytes(response) {
    if (!response.ok || !response.body?.getReader) throw new Error('Account blob is unavailable');
    const reader = response.body.getReader();
    const chunks = [];
    let size = 0;
    try {
        for (;;) {
            const { value, done } = await reader.read();
            if (done) break;
            size += value.byteLength;
            if (size > maxBlob) {
                await reader.cancel();
                throw new Error('A blob exceeds the transfer limit');
            }
            chunks.push(value);
        }
    } finally { reader.releaseLock(); }
    return new Blob(chunks);
}

async function loadMail(expected, guard) {
    if (!expected) return [];
    if (!Number.isSafeInteger(expected) || expected < 0 || expected > maxMail) throw new Error('Mail exceeds the transfer limit');
    const messages = [];
    const seen = new Set();
    for (const trashed of [false, true]) {
        let after = '';
        do {
            guard();
            const p = new URLSearchParams({ cursor_paging: '1', per_page: '200', trashed: trashed ? '1' : '0' });
            if (after) p.set('cursor', after);
            const page = await download('/mail/messages?' + p.toString());
            if (!Array.isArray(page.data) || !page.meta) throw new Error('Mail index is unavailable');
            for (const message of page.data) {
                if (!uuid.test(message.id) || seen.has(message.id) || messages.length >= expected) {
                    throw new Error('Mail archive changed during export');
                }
                seen.add(message.id);
                messages.push(message);
            }
            const next = page.meta.next_cursor;
            if (next != null && (typeof next !== 'string' || !next || !page.data.length || next === after)) {
                throw new Error('Invalid archive cursor');
            }
            after = next;
        } while (after);
    }
    if (messages.length !== expected) throw new Error('Mail archive changed during export');
    return messages;
}

async function wrapMailForArchive(messages, blobs, key, crypto, vault, guard) {
    if (!messages.length) return [];
    const identity = await vault.ensureIdentityKeys();
    async function wrap(input) {
        const raw = crypto.unb64(await VaultShareCrypto.unwrapVaultKey(input, identity.sk, identity.mlkemSeed));
        try {
            guard();
            return vault.sealContentKeyWith(raw, key);
        } finally { raw.fill(0); }
    }
    const records = [];
    for (const message of messages) {
        const descriptor = { module: 'mail', id: message.id, wrap: await wrap(message.sealed_key) };
        blobs.set(collectionKey('mail', message.id), descriptor);
        if (Boolean(message.envelope) !== Boolean(message.envelope_key)) throw new Error('Mail envelope has lost its key');
        const envelopeWrap = message.envelope ? await wrap(message.envelope_key) : null;
        records.push({
            id: message.id, folder: message.folder, saved_at: message.created_at,
            trashed: message.trashed, envelope: message.envelope, envelopeWrap,
        });
    }
    return records;
}

/** Seal a non-extractable archive manifest under a separate passphrase. The
 * original vault key is never written to the archive, even in wrapped form. */
export async function exportAccountArchive(passphrase, guard, progress, vault = window.Vault) {
    validatePassphrase(passphrase);
    const crypto = await vaultCryptoPrimitives();
    guard();
    const salt = crypto.randomBytes(crypto.SALTBYTES);
    const key = crypto.deriveKek(passphrase, salt, kdfOps, kdfMemory);
    try {
        const snapshot = await download('/account/transfer');
        guard();
        if (snapshot.owned_spaces) {
            throw new Error('Owned shared spaces require a private copy', { cause: { ownedSpaces: snapshot.owned_spaces } });
        }
        const messages = await loadMail(snapshot.mail, guard);
        const roots = [];
        const blobs = new Map();
        for (const [name, current] of Object.entries(snapshot.roots)) {
            const history = [];
            for (const record of [...(snapshot.history[name] ?? []), current]) {
                guard();
                const data = await readRootData(name, record, vault);
                const { bindings } = transferReferences(name, data);
                for (const binding of bindings) {
                    rememberBlob(binding, blobs, key, vault);
                    // The archive stores one transferable content key per object.
                    binding.node[binding.key] = null;
                }
                history.push({ version: record.version, saved_at: record.saved_at ?? null, data });
            }
            roots.push({ name, current: history.pop(), history });
        }
        const mail = await wrapMailForArchive(messages, blobs, key, crypto, vault, guard);
        if (!roots.length && !mail.length) throw new Error('There is no stored data to transfer');
        let total = 0;
        const payloads = [];
        for (const blob of blobs.values()) {
            if (blobs.size > maxObjects) throw new Error('The transfer contains too many objects');
            guard();
            const file = await blobBytes(await fetch('/' + blob.module + '/raw/' + blob.id, {
                credentials: 'same-origin', cache: 'no-store',
            }));
            total += file.size;
            if (total > maxBuffer) throw new Error('The archive exceeds this browser transfer limit');
            blob.size = file.size;
            const bytes = await file.arrayBuffer();
            const plaintext = vault.decryptFileWith(bytes, blob.wrap, key);
            try {
                if (blob.metadata) {
                    const { bindings } = transferReferences('gallery', json(plaintext));
                    for (const binding of bindings) {
                        if (binding.ref !== 'cropRef') throw new Error('Unknown gallery metadata relation');
                        rememberBlob(binding, blobs, key, vault);
                    }
                }
            } finally { plaintext.fill(0); }
            blob.hash = await sha256(bytes, crypto);
            payloads.push(file);
            progress(payloads.length, blobs.size);
        }
        guard();
        const latest = await download('/account/transfer');
        if (!sameRootVersions(snapshot.roots, latest.roots)
            || JSON.stringify(snapshot.history) !== JSON.stringify(latest.history) || latest.mail !== snapshot.mail || latest.owned_spaces
            || JSON.stringify(await loadMail(latest.mail, guard)) !== JSON.stringify(messages)) {
            throw new Error('Account data changed during export');
        }
        const used = new Set();
        checkMailManifest(mail, blobs, used);
        collectImportPlan(roots, blobs, used);
        const plain = encoder.encode(JSON.stringify({ version: 1, roots, mail, blobs: [...blobs.values()] }));
        let sealed;
        try {
            if (plain.length > maxHeader * 3 / 4) throw new Error('The account index exceeds the transfer limit');
            sealed = crypto.seal(plain, key);
        } finally { plain.fill(0); }
        const { cipher, nonce } = sealed;
        const header = encoder.encode(JSON.stringify({ salt: crypto.b64(salt), cipher, nonce }));
        if (header.length > maxHeader) throw new Error('The account index exceeds the transfer limit');
        const length = new Uint8Array(4);
        new DataView(length.buffer).setUint32(0, header.length, true);
        guard();
        return new Blob([magic, length, header, ...payloads], { type: 'application/octet-stream' });
    } finally { key.fill(0); }
}

async function openArchive(file, passphrase, crypto) {
    validatePassphrase(passphrase);
    if (file.size > maxBuffer + maxHeader + magic.length + 4) throw new Error('Account archive exceeds the transfer limit');
    if (await file.slice(0, magic.length).text() !== magic) throw new Error('Unknown account archive format');
    const lengthBuffer = await file.slice(magic.length, magic.length + 4).arrayBuffer();
    if (lengthBuffer.byteLength !== 4) throw new Error('Account archive is incomplete');
    const length = new DataView(lengthBuffer).getUint32(0, true);
    let offset = magic.length + 4 + length;
    if (!length || length > maxHeader || offset > file.size) throw new Error('Invalid account archive header');
    const header = json(await file.slice(magic.length + 4, offset).arrayBuffer());
    requireObject(header);
    if (typeof header.salt !== 'string' || typeof header.nonce !== 'string' || typeof header.cipher !== 'string') throw new Error('Invalid account archive header');
    const salt = crypto.unb64(header.salt);
    if (salt.length !== crypto.SALTBYTES) throw new Error('Invalid archive salt');
    const key = crypto.deriveKek(passphrase, salt, kdfOps, kdfMemory);
    try {
        const opened = crypto.open(header.cipher, header.nonce, key);
        let manifest;
        try { manifest = json(opened); } finally { opened.fill(0); }
        requireObject(manifest);
        if (manifest.version !== 1 || !Array.isArray(manifest.roots) || !Array.isArray(manifest.blobs)
            || !Array.isArray(manifest.mail) || (!manifest.roots.length && !manifest.mail.length)
            || manifest.roots.length > 20 || manifest.blobs.length > maxObjects || manifest.mail.length > maxMail) {
            throw new Error('Invalid account archive index');
        }
        const blobs = new Map();
        const disks = new Set(['files', 'gallery', 'contacts', 'invoices', 'explore', 'mail']);
        for (const blob of manifest.blobs) {
            requireObject(blob);
            if (!disks.has(blob.module) || typeof blob.id !== 'string' || !uuid.test(blob.id)
                || blob.metadata != null && (blob.metadata !== true && blob.metadata !== false || blob.module !== 'gallery' && blob.metadata)
                || typeof blob.wrap !== 'string' || typeof blob.hash !== 'string' || !Number.isSafeInteger(blob.size)
                || blob.size < 45 || blob.size > maxBlob || offset + blob.size > file.size) {
                throw new Error('Invalid account blob descriptor');
            }
            const identity = collectionKey(blob.module, blob.id);
            if (blobs.has(identity)) throw new Error('Duplicate account blob');
            blobs.set(identity, { ...blob, payload: file.slice(offset, offset + blob.size) });
            offset += blob.size;
        }
        if (offset !== file.size) throw new Error('Unexpected account archive data');
        return { roots: manifest.roots, mail: manifest.mail, blobs, key };
    } catch (error) {
        key.fill(0);
        throw error;
    }
}

async function uploadBlob(runPath, blob, guard) {
    guard();
    const data = new FormData();
    data.append('file', blob.payload, 'blob.enc');
    const url = runPath + '/objects/' + blob.module;
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
        },
        body: data,
    });
    if (!response.ok) throw new Error('Destination storage rejected an account blob');
    const row = await response.json();
    if (!row.id || !uuid.test(row.id)) throw new Error('Destination returned an invalid object ID');
    const uploaded = await blobBytes(await fetch(runPath + '/objects/' + row.id, {
        credentials: 'same-origin', cache: 'no-store',
    }));
    guard();
    return { id: row.id, uploaded };
}

function checkTransferRecord(record) {
    requireObject(record);
    requireObject(record.data);
    if (!Number.isSafeInteger(record.version) || record.version < 1 || record.version >= 2147483647
        || record.saved_at !== null && typeof record.saved_at !== 'string' || record.data.v !== 3) {
        throw new Error('Invalid portable data version');
    }
}

function collectImportPlan(roots, blobs, used) {
    const seen = new Set();
    return roots.map(root => {
        requireObject(root);
        moduleName(root.name);
        if (seen.has(root.name) || !Array.isArray(root.history) || root.history.length > 100) {
            throw new Error('Duplicate store or invalid history');
        }
        seen.add(root.name);
        let previous = 0;
        const versions = [...root.history, root.current].map(record => {
            checkTransferRecord(record);
            if (Object.hasOwn(sharded, root.name)) sharded[root.name]().assertTransferData(record.data);
            if (previous >= record.version) throw new Error('Account store versions are not ordered');
            previous = record.version;
            const { bindings, secondary } = transferReferences(root.name, record.data, true);
            for (const { disk, id } of [...bindings, ...secondary]) {
                const identity = collectionKey(disk, id);
                if (!blobs.has(identity)) throw new Error('A referenced account blob is missing from this archive');
                used.add(identity);
            }
            for (const { disk, id, ref } of bindings) {
                if (Boolean(blobs.get(collectionKey(disk, id)).metadata) !== (disk === 'gallery' && ref === 'metaRef')) {
                    throw new Error('Gallery metadata descriptor does not match its stored role');
                }
            }
            return { record, bindings, secondary };
        });
        return { name: root.name, versions };
    });
}

async function prepareRoot(name, data, vault, guard, stageBlob) {
    if (Object.hasOwn(sharded, name)) return sharded[name]().prepareTransferRoot(data, guard, stageBlob);
    return { ciphertext: vault.sealManifest({ scope: 'module/' + moduleName(name), data }), refs: [] };
}

async function prepareMail(mail, blobs, key, crypto, vault, guard) {
    const seen = new Set();
    if (!mail.length) return [];
    const identity = await vault.ensureIdentityKeys();
    const messages = [];
    for (const message of mail) {
        guard();
        const blob = blobs.get(collectionKey('mail', message.id));
        const source = await blob.payload.arrayBuffer();
        const plaintext = vault.decryptFileWith(source, blob.wrap, key);
        let dedup;
        try {
            dedup = await mailTag(vault.vk, plaintext);
        } finally { plaintext.fill(0); }
        if (seen.has(dedup)) throw new Error('Duplicate archived message');
        seen.add(dedup);
        async function wrapForDestination(wrap) {
            const raw = vault.unwrapContentKeyWith(wrap, key);
            try {
                const sealed = await VaultShareCrypto.wrapVaultKeyFor(crypto.b64(raw), identity.pub, identity.mlkemEk);
                guard();
                // Confirm this destination identity can recover the newly wrapped material.
                if (await VaultShareCrypto.unwrapVaultKey(sealed, identity.sk, identity.mlkemSeed) !== crypto.b64(raw)) {
                    throw new Error('Destination identity failed verification');
                }
                return sealed;
            } finally { raw.fill(0); }
        }
        let envelopeKey = null;
        if (message.envelope !== null) {
            const bytes = crypto.unb64(message.envelope);
            vault.decryptFileWith(bytes, message.envelopeWrap, key).fill(0);
            envelopeKey = await wrapForDestination(message.envelopeWrap);
        }
        messages.push({
            id: message.id, folder: message.folder, saved_at: message.saved_at, trashed: message.trashed,
            dedup, sealed_key: await wrapForDestination(blob.wrap), envelope: message.envelope, envelope_key: envelopeKey,
        });
    }
    return messages;
}

function checkMailManifest(mail, blobs, used) {
    for (const message of mail) {
        requireObject(message);
        const identity = collectionKey('mail', message.id);
        if (typeof message.id !== 'string' || !uuid.test(message.id) || !blobs.has(identity) || used.has(identity)
            || typeof message.folder !== 'string' || !message.folder || message.folder.length > 255
            || typeof message.trashed !== 'boolean'
            || message.saved_at !== null && typeof message.saved_at !== 'string'
            || (message.envelope === null ? message.envelopeWrap !== null
                : typeof message.envelope !== 'string' || message.envelope.length > 65536 || typeof message.envelopeWrap !== 'string')) {
            throw new Error('Invalid archived message');
        }
        used.add(identity);
    }
}

function destinationWrap(blob, key, vault) {
    const raw = vault.unwrapContentKeyWith(blob.wrap, key);
    try { return vault.sealContentKeyWith(raw, vault.vk); } finally { raw.fill(0); }
}

export async function importAccountArchive(file, passphrase, accountPassword, guard, progress, vault = window.Vault) {
    const crypto = await vaultCryptoPrimitives();
    const { roots, mail, blobs, key } = await openArchive(file, passphrase, crypto);
    try {
        const used = new Set();
        checkMailManifest(mail, blobs, used);
        const plan = collectImportPlan(roots, blobs, used);
        guard();
        const target = await download('/account/transfer');
        if (Object.keys(target.roots).length || target.mail || target.owned_spaces) throw new Error('Use an empty destination vault');
        for (const blob of blobs.values()) {
            guard();
            const bytes = await blob.payload.arrayBuffer();
            if (await sha256(bytes, crypto) !== blob.hash) throw new Error('The archive payload has changed');
            const plaintext = vault.decryptFileWith(bytes, blob.wrap, key);
            try {
                if (blob.metadata) {
                    const data = json(plaintext);
                    const { bindings } = transferReferences('gallery', data);
                    for (const { disk, id, ref } of bindings) {
                        const identity = collectionKey(disk, id);
                        if (!blobs.has(identity) || blobs.get(identity).metadata || ref !== 'cropRef') {
                            throw new Error('Invalid gallery metadata relation');
                        }
                        used.add(identity);
                    }
                    blob.prepareMetadata = async () => {
                        blob.cropRefs = [];
                        for (const { node, ref, id, disk, key: field } of bindings) {
                            const crop = blobs.get(collectionKey(disk, id));
                            node[field] = destinationWrap(crop, key, vault);
                            node[ref] = crop.destination;
                            blob.cropRefs.push(crop.destination);
                        }
                        const encrypted = vault.encryptContentWith(encoder.encode(JSON.stringify(data)), {
                            name: 'blob.enc', mime: 'application/octet-stream',
                        }, key);
                        blob.wrap = encrypted.encFileKey;
                        return padBlob(encrypted.blob);
                    };
                }
            } finally { plaintext.fill(0); }
        }
        if (used.size !== blobs.size) throw new Error('Unexpected unreferenced archive data');
        guard();
        const opened = await fetch('/account/transfer/begin', {
            method: 'POST', headers: jsonHeaders(), body: JSON.stringify({ current_password: accountPassword }),
        });
        const reply = await opened.json();
        if (!opened.ok) {
            throw new Error('The transfer could not be authorized', { cause: { waitForStaging: reply.error === 'staging_pending' } });
        }
        const { id: run } = reply;
        if (typeof run !== 'string' || !uuid.test(run)) throw new Error('Invalid transfer identifier');
        const runPath = '/account/transfer/' + run;
        const preparedMail = await prepareMail(mail, blobs, key, crypto, vault, guard);

        const stageBlob = async (module, payload) => {
            const expected = await sha256(await payload.arrayBuffer(), crypto);
            const { id, uploaded } = await uploadBlob(runPath, { module, payload }, guard);
            if (uploaded.size !== payload.size || await sha256(await uploaded.arrayBuffer(), crypto) !== expected) {
                throw new Error('Destination did not preserve an account shard');
            }
            return id;
        };
        let complete = 0;
        const ordinary = [...blobs.values()].filter(blob => !blob.metadata);
        const metadata = [...blobs.values()].filter(blob => blob.metadata);
        for (const blob of [...ordinary, ...metadata]) {
            guard();
            if (blob.metadata) {
                blob.payload = await blob.prepareMetadata();
                blob.size = blob.payload.size;
                blob.hash = await sha256(await blob.payload.arrayBuffer(), crypto);
            }
            const { id, uploaded } = await uploadBlob(runPath, blob, guard);
            if (uploaded.size !== blob.size || await sha256(await uploaded.arrayBuffer(), crypto) !== blob.hash) {
                throw new Error('Destination did not preserve an account blob');
            }
            blob.destination = id;
            progress(++complete, blobs.size);
        }

        const manifest = [];
        const refs = new Map();
        function addRef(target, module, id) {
            if (module === 'mail') return;
            if (!target.has(module)) target.set(module, new Set());
            target.get(module).add(id);
        }
        const groups = target => [...target].map(([module, ids]) => ({ module, ids: [...ids] }));
        // Preflight authenticated every descriptor, including crop objects that
        // are referenced only from sealed gallery metadata.
        for (const blob of blobs.values()) addRef(refs, blob.module, blob.destination);
        for (const store of plan) {
            const history = [];
            for (const { record, bindings, secondary } of store.versions) {
                const versionRefs = new Map();
                for (const { node, ref, key: field, disk, id } of bindings) {
                    const blob = blobs.get(collectionKey(disk, id));
                    node[field] = destinationWrap(blob, key, vault);
                    node[ref] = blob.destination;
                    addRef(versionRefs, disk, blob.destination);
                    if (blob.metadata) {
                        node.faceCropRefs = [...blob.cropRefs];
                        for (const crop of blob.cropRefs) addRef(versionRefs, disk, crop);
                    }
                }
                for (const { node, ref, disk, id } of secondary) {
                    node[ref] = blobs.get(collectionKey(disk, id)).destination;
                    addRef(versionRefs, disk, node[ref]);
                }
                const staged = await prepareRoot(store.name, record.data, vault, guard, stageBlob);
                for (const id of staged.refs) {
                    addRef(refs, store.name, id);
                    addRef(versionRefs, store.name, id);
                }
                history.push({
                    version: record.version, ciphertext: staged.ciphertext, saved_at: record.saved_at, refs: groups(versionRefs),
                });
            }
            const { version, ciphertext, refs: currentRefs } = history.pop();
            manifest.push({ store: store.name, version, ciphertext, refs: currentRefs, history });
        }
        guard();
        let saved;
        try {
            const response = await fetch(runPath, {
                method: 'POST', headers: jsonHeaders(),
                body: JSON.stringify({
                    roots: manifest,
                    mail: preparedMail.map(row => ({ ...row, id: blobs.get(collectionKey('mail', row.id)).destination })),
                    refs: groups(refs),
                }),
            });
            if (response.ok) saved = await response.json();
        } catch { /* Publication may have completed before the response was lost. */ }
        if (saved?.state !== 'completed') saved = await download(runPath);
        if (saved.state !== 'completed' || saved.stores !== manifest.length || saved.mail !== preparedMail.length) {
            throw new Error('The destination has no completed transfer receipt');
        }
        return saved.stores + saved.mail;
    } finally { key.fill(0); }
}
