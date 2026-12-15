import { padmeSize } from './padme';

// Keep each HTTP body near the size of one object storage part.
const PART_LIMIT = 8 * 1024 * 1024;
export const needsMultipart = size => padmeSize(window.Vault.ciphertextSize(size)) > PART_LIMIT;

function failure(status) {
    return status === 413 ? Object.assign(new Error('quota'), { quota: true }) : Object.assign(new Error('http:' + status), { status });
}

// S3 accepts replacement of a numbered part, and completion is idempotent
// for the same ordered etags. Never replay a non-idempotent init or plain POST.
export async function retryTransfer(send, assertUnlocked) {
    for (let attempt = 0; ; attempt++) {
        assertUnlocked();
        try { return await send(); }
        catch (error) {
            if (attempt >= 3 || !(error.message === 'network' || error.message === 'timeout'
                || [408, 429, 500, 502, 503, 504].includes(error.status))) throw error;
            if (globalThis.navigator?.onLine === false && window.addEventListener) {
                await new Promise(resolve => {
                    const resume = () => {
                        clearTimeout(timer);
                        window.removeEventListener('online', resume);
                        window.removeEventListener('ledgerline-vault-lock', resume);
                        resolve();
                    };
                    const timer = setTimeout(resume, 60000);
                    window.addEventListener('online', resume);
                    window.addEventListener('ledgerline-vault-lock', resume);
                });
            } else {
                await new Promise(resolve => setTimeout(resolve, 300 * 2 ** attempt + Math.random() * 100));
            }
        }
    }
}

function uploadPart(url, csrf, token, part, bytes, progress) {
    return new Promise((resolve, reject) => {
        const data = new FormData();
        data.append('_token', csrf);
        data.append('token', token);
        data.append('part', part);
        data.append('chunk', new Blob([bytes]), 'chunk');
        const xhr = new XMLHttpRequest();
        xhr.open('POST', url);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.timeout = 600000;
        xhr.upload.onprogress = ev => {
            if (ev.lengthComputable) progress(Math.min(bytes.length, ev.loaded));
        };
        xhr.onload = () => {
            if (xhr.status < 200 || xhr.status >= 300) return reject(failure(xhr.status));
            try {
                const result = JSON.parse(xhr.responseText);
                if (result.part !== part || !result.etag) throw new Error('bad_response');
                resolve(result.etag);
            } catch (e) { reject(e); }
        };
        xhr.onerror = () => reject(Object.assign(new Error('network'), { unreadable: true }));
        xhr.ontimeout = () => reject(new Error('timeout'));
        xhr.onabort = () => reject(new Error('abort'));
        xhr.send(data);
    });
}

// One bounded part buffer plus a single 4 MiB authenticated frame. Only
// ciphertext, random padding and protocol metadata leave the browser.
export async function uploadEncryptedParts(file, entry, uploadUrl, csrf, sharedKey = null, active = () => true) {
    if (entry) entry.state = 'uploading';
    const vault = window.Vault;
    const assertUnlocked = () => { if (!active() || !vault.unlocked()) throw new Error('locked'); };
    assertUnlocked();
    const cipherSize = vault.ciphertextSize(file.size);
    const size = padmeSize(cipherSize);
    const post = async (action, body) => {
        const response = await fetch(uploadUrl + '/' + action, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(body),
            signal: AbortSignal.timeout(90000),
        }).catch(error => {
            throw new Error(error.name === 'TimeoutError' ? 'timeout' : 'network');
        });
        if (!response.ok) throw failure(response.status);
        return response.json();
    };
    const { token, id, partSize } = await post('init', { size });
    if (!token) throw new Error('bad_response');
    try {
        if (!id || !Number.isSafeInteger(partSize) || partSize < 1 || partSize > PART_LIMIT || Math.ceil(size / partSize) > 10000) {
            throw new Error('bad_response');
        }
        assertUnlocked();
        const enc = sharedKey ? vault.newContentEncryptorWith(sharedKey) : vault.newContentEncryptor();
        const buffer = new Uint8Array(partSize);
        const parts = [];
        let used = 0, sent = 0;
        const flush = async () => {
            assertUnlocked();
            const part = parts.length + 1;
            const etag = await retryTransfer(() => uploadPart(uploadUrl + '/part', csrf, token, part, buffer.subarray(0, used), loaded => {
                if (entry) entry.progress = Math.max(entry.progress || 0, Math.min(99, Math.round((sent + loaded) * 100 / size)));
            }), assertUnlocked);
            parts.push({ part, etag });
            sent += used;
            used = 0;
        };
        const feed = async bytes => {
            for (let offset = 0; offset < bytes.length;) {
                const n = Math.min(bytes.length - offset, buffer.length - used);
                buffer.set(bytes.subarray(offset, offset + n), used);
                offset += n;
                used += n;
                if (used === buffer.length) await flush();
            }
        };
        await feed(enc.header);
        for (let start = 0; start < file.size || start === 0; start += enc.chunkSize) {
            assertUnlocked();
            const end = Math.min(start + enc.chunkSize, file.size);
            const bytes = new Uint8Array(await file.slice(start, end).arrayBuffer());
            if (bytes.length !== end - start) throw new Error('read');
            await feed(enc.encryptChunk(bytes, end === file.size));
        }
        if (sent + used !== cipherSize) throw new Error('read');
        // Web Crypto limits each getRandomValues call to 65,536 bytes.
        for (let left = size - cipherSize; left > 0;) {
            const length = Math.min(buffer.length - used, left, 65536);
            crypto.getRandomValues(buffer.subarray(used, used + length));
            used += length;
            left -= length;
            if (used === buffer.length) await flush();
        }
        if (used) await flush();
        assertUnlocked();
        const encFileKey = enc.sealKey();
        const result = await retryTransfer(() => post('complete', { token, parts }), assertUnlocked);
        if (result.id !== id) throw new Error('bad_response');
        if (entry) entry.progress = 100;
        return { id, encFileKey };
    } catch (error) {
        try { await post('abort', { token }); } catch { /* storage lifecycle expires abandoned parts */ }
        throw error;
    }
}
