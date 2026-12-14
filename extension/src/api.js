// Thin client for the Ledgerline /api/v1 endpoints. The server is the user's
// own self-hosted instance (base URL set during pairing). All data responses
// are opaque ciphertext / a sealed manifest — the server stays zero-knowledge.

async function call(base, path, { method = 'GET', token = null, body = null } = {}) {
    const headers = { Accept: 'application/json' };
    if (token) headers.Authorization = 'Bearer ' + token;
    if (body) headers['Content-Type'] = 'application/json';
    const res = await fetch(base.replace(/\/+$/, '') + '/api/v1' + path, {
        method,
        cache: 'no-store',
        redirect: 'error',
        headers,
        body: body ? JSON.stringify(body) : undefined,
    });
    return res;
}

/** Claim a one-time pairing code (from the web profile) → pending approval. */
export async function pair(base, code, deviceName) {
    const res = await call(base, '/auth/pair', { method: 'POST', body: { code, device_name: deviceName } });
    if (! res.ok) throw new Error('pair failed');
    return res.json();
}

/** Poll for the bearer token once the owner approves the device in the web UI. */
export async function collect(base, code) {
    const res = await call(base, '/auth/pair/collect', { method: 'POST', body: { code } });
    if (! res.ok) throw new Error('collect failed');
    return res.json(); // { status: 'pending' } | { status: 'approved', token, user }
}

/** Vault KDF params + wrapped key (for the local passphrase unlock). */
export async function getVault(base, token) {
    const res = await call(base, '/vault', { token });
    if (res.status === 401) throw new Error('unauthorized');
    if (! res.ok) throw new Error('vault fetch failed');
    return res.json();
}

/**
 * The sealed store for one module ({ ciphertext, version }). Store v3 per-module
 * split: each module (passwords/bookmarks/sharing/…) has its own sealed row.
 */
export async function getStore(base, token, module) {
    const res = await call(base, '/store/' + encodeURIComponent(module), { token });
    if (res.status === 401) throw new Error('unauthorized');
    if (! res.ok) throw new Error('store fetch failed');
    return res.json();
}

/** Write one module's sealed store back with optimistic concurrency (409 on conflict). */
export async function saveStore(base, token, module, ciphertext, version) {
    return call(base, '/store/' + encodeURIComponent(module), { method: 'PUT', token, body: { ciphertext, version } });
}

// ---- Sharded store (merge-safety spec §3b: passwords) ----

/** The sealed sharded root ({ ciphertext, version }) for a prefix (e.g. 'passwords'). */
export async function getShardedRoot(base, token, prefix) {
    const res = await call(base, '/' + prefix + '/store', { token });
    if (res.status === 401) throw new Error('unauthorized');
    if (! res.ok) throw new Error('sharded root fetch failed');
    return res.json();
}

/** Write the sealed sharded root with optimistic concurrency + the shard-ref list. */
export async function saveShardedRoot(base, token, prefix, ciphertext, version, shards) {
    return call(base, '/' + prefix + '/store', { method: 'PUT', token, body: { ciphertext, version, shards } });
}

/** Upload one opaque shard blob (raw bytes). Returns { id } (the blob uuid). */
export async function uploadShardBlob(base, token, prefix, bytes) {
    const form = new FormData();
    form.append('file', new Blob([bytes], { type: 'application/octet-stream' }), 'shard.enc');
    const res = await fetch(base.replace(/\/+$/, '') + '/api/v1/' + prefix + '/upload', {
        method: 'POST',
        redirect: 'error',
        headers: { Accept: 'application/json', Authorization: 'Bearer ' + token },
        body: form,
    });
    if (! res.ok) throw new Error('shard upload failed');
    return res.json();
}

/** Download one shard blob's opaque ciphertext bytes → Uint8Array. */
export async function rawShardBlob(base, token, prefix, ref) {
    const res = await fetch(base.replace(/\/+$/, '') + '/api/v1/' + prefix + '/raw/' + encodeURIComponent(ref), {
        cache: 'no-store',
        redirect: 'error',
        headers: { Authorization: 'Bearer ' + token },
    });
    if (! res.ok) { const e = new Error('shard fetch failed'); e.status = res.status; throw e; }
    return new Uint8Array(await res.arrayBuffer());
}

/** 2fa.directory hint map, proxied by the user's own server (SSRF-guarded,
 *  cached, method-filtered, http(s)-docs-only). Returns { domain: docUrl }.
 *  The extension never fetches 2fa.directory directly — only via this route. */
export async function getTfaDirectory(base, token) {
    const res = await call(base, '/passwords/tfa-directory', { token });
    if (! res.ok) throw new Error('tfa fetch failed');
    const data = await res.json();
    return (data && data.entries) || {};
}

/** The user's own published hybrid identity key material (caller-scoped, §6.3).
 *  { public_key, wrapped_secret_key, fingerprint, mlkem_public_key,
 *    wrapped_mlkem_secret_key } — nulls if none published. The ML-KEM fields are
 *  required to unwrap shared-vault keys (hybrid X25519+ML-KEM-768). */
export async function getUserKeys(base, token) {
    const res = await call(base, '/vaults/keys', { token });
    if (res.status === 401) throw new Error('unauthorized');
    if (! res.ok) throw new Error('keys fetch failed');
    return res.json();
}

/** This user's shared-vault memberships.
 *  [{ vault_id, role, status, wrapped_vault_key }] */
export async function getVaults(base, token) {
    const res = await call(base, '/vaults', { token });
    if (res.status === 401) throw new Error('unauthorized');
    if (! res.ok) throw new Error('vaults fetch failed');
    return res.json();
}

/** A shared vault's sealed store ({ sealed_manifest, version }). */
export async function getVaultStore(base, token, vaultId) {
    const res = await call(base, '/vaults/' + encodeURIComponent(vaultId) + '/store', { token });
    if (res.status === 401) throw new Error('unauthorized');
    if (! res.ok) throw new Error('vault store fetch failed');
    return res.json();
}

/** Revoke this bearer server-side (unpair). */
export async function logout(base, token) {
    try { await call(base, '/auth/session', { method: 'DELETE', token }); } catch (e) { /* best effort */ }
}
