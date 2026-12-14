// Driven by EncryptedPostgresRestoreTest. Each invocation has an empty client key cache.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createHash, randomBytes } from 'node:crypto';
import { canonicalJSON } from '../../resources/js/shared/canonical-json.js';
import { padBlob } from '../../resources/js/shared/padme.js';
import { bucketOf, recommendedShardBits, shardHash } from '../../resources/js/shared/shard.js';
import { readRoot } from '../../resources/js/shared/store-scope.js';

const input = JSON.parse(readFileSync(0, 'utf8'));
const seed = process.argv[2] === 'seed';
let { vault, identity } = input;
globalThis.document = { querySelector: () => null };
globalThis.fetch = async (url, { method = 'GET', body } = {}) => {
    if (url === '/vaults/keys') {
        if (method === 'PUT') {
            assert.ok(seed, 'Restored identity missing');
            identity = JSON.parse(body);
        }
        return Response.json(identity ?? {});
    }
    assert.equal(url, '/vault');
    if (method === 'GET') return Response.json(vault);
    assert.equal(method, seed ? 'POST' : 'PUT');
    vault = JSON.parse(body);
    return Response.json({ configured: true, version: seed ? 0 : 1 });
};
const { Vault, VaultShareCrypto } = await import('../../resources/js/vault.js');
const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const isFolder = name => name === 'shared-folders';

async function generate() {
    const recovery = await Vault.setup(input.password);
    const keys = await Vault.ensureIdentityKeys();
    const folderKey = await VaultShareCrypto.newVaultKey();
    const wrapped = await VaultShareCrypto.wrapVaultKeyFor(folderKey, keys.pub, keys.mlkemEk);
    const records = {};
    for (const [name, ref] of Object.entries(input.refs)) {
        const id = ref.replaceAll('-', '');
        const rows = [{ id, text: input.canary + name + ' 🌍 ' + randomBytes(64).toString('hex') }];
        const bytes = Buffer.from(name === 'mail'
            ? 'Subject: Recovery fixture\r\n\r\n' + rows[0].text
            : canonicalJSON(rows));
        if (name === 'mail') {
            const { sealedKey, blob } = await Vault.sealMailBlob(bytes);
            records[name] = { root: sealedKey, blob: Buffer.from(blob).toString('base64'), digest: digest(bytes) };
            continue;
        }
        const meta = { name: name + '.json', mime: 'application/json' };
        const key = Buffer.from(folderKey, 'base64');
        const enc = isFolder(name) ? Vault.encryptContentWith(bytes, meta, key) : Vault.encryptContent(bytes, meta);
        const blob = Buffer.from(await (await padBlob(enc.blob)).arrayBuffer()).toString('base64');
        const file = { id, blob: ref, encFileKey: enc.encFileKey, ...meta, size: bytes.length, versions: [] };
        let root;
        if (isFolder(name)) {
            root = await VaultShareCrypto.sealVaultManifest({ v: 1, folders: [], files: [file] }, key);
        } else if (name === 'explore') {
            const tracks = [{ id, rawBlobId: ref, rawBlobKey: enc.encFileKey }];
            root = Vault.sealManifest({ scope: 'module/explore', data: { v: 3, tracks, couplings: {}, settings: {} } });
        } else {
            const shardBits = recommendedShardBits(rows.length);
            const shard = { ref, key: enc.encFileKey, hash: await shardHash(rows), count: rows.length, bucket: bucketOf(id, shardBits) };
            root = Vault.sealManifest({ scope: 'shard/' + name, data: { v: 3, suite: 1, shardBits, shards: [shard], caps: {} } });
        }
        records[name] = { root, blob, digest: digest(bytes) };
    }
    const modules = {};
    for (const module of input.modules) {
        const data = { v: 3, marker: input.canary + module, value: randomBytes(64).toString('hex') };
        modules[module] = {
            root: Vault.sealManifest({ scope: 'module/' + module, data }),
            digest: digest(canonicalJSON(data)),
        };
    }
    return { vault, identity, wrapped, recovery, records, modules };
}

async function restore() {
    if (input.recovery) {
        await Vault.recover(input.recovery);
        await Vault.setPassphrase(randomBytes(32).toString('hex'));
    } else {
        await Vault.unlock(input.password);
    }
    const keys = await Vault.ensureIdentityKeys();
    const folderKey = await VaultShareCrypto.unwrapVaultKey(input.wrapped, keys.sk, keys.mlkemSeed);
    const results = {};
    for (const [name, { ref, root, blob }] of Object.entries(input.records)) {
        const cipher = Uint8Array.from(Buffer.from(blob, 'base64'));
        let bytes;
        if (name === 'mail') {
            bytes = await Vault.decryptMailBlob(root, cipher);
        } else if (isFolder(name)) {
            const key = Buffer.from(folderKey, 'base64');
            const [file] = (await VaultShareCrypto.openVaultManifest(root, key)).files;
            assert.equal(file.blob, ref);
            bytes = Vault.decryptFileWith(cipher, file.encFileKey, key);
        } else if (name === 'explore') {
            const [track] = readRoot('module/explore', Vault.openManifest(root)).tracks;
            assert.equal(track.rawBlobId, ref);
            bytes = Vault.decryptFile(cipher, track.rawBlobKey);
        } else {
            const [shard] = readRoot('shard/' + name, Vault.openManifest(root)).shards;
            assert.equal(shard.ref, ref);
            bytes = Vault.decryptFile(cipher, shard.key);
            assert.equal(await shardHash(JSON.parse(new TextDecoder().decode(bytes))), shard.hash);
        }
        results[name] = digest(bytes);
    }
    for (const [module, root] of Object.entries(input.modules)) {
        const envelope = Vault.openManifest(root);
        assert.throws(() => readRoot('module/explore', envelope));
        results['module/' + module] = digest(canonicalJSON(readRoot('module/' + module, envelope)));
    }
    return results;
}

process.stdout.write(JSON.stringify(seed ? await generate() : await restore()));
