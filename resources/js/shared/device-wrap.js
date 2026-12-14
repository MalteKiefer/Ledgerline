// The origin can use this key but WebCrypto will not export it. This protects
// copied storage values, not an unlocked browser or untrusted code on the origin.
async function deviceKey(create) {
    const db = await new Promise((resolve, reject) => {
        const request = indexedDB.open('ll-vault', 1);
        request.onupgradeneeded = () => request.result.createObjectStore('session');
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
        request.onblocked = () => reject(new Error('Device storage blocked'));
    });
    try {
        const candidate = create && await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
        // Serialize first use across tabs. Two independently generated keys must
        // never overwrite each other after ciphertext has been saved.
        return await new Promise((resolve, reject) => {
            const tx = db.transaction('session', 'readwrite');
            const store = tx.objectStore('session');
            store.delete('vk');
            store.delete('wrapKey');
            const request = store.get('device-v2');
            request.onsuccess = () => {
                if (!request.result && create) store.add(candidate, 'device-v2');
            };
            tx.onabort = () => reject(tx.error);
            tx.oncomplete = () => resolve(request.result || candidate);
        });
    } finally { db.close(); }
}

export async function wrapDevice(bytes, context) {
    const key = await deviceKey(true);
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const additionalData = new TextEncoder().encode(context);
    const cipher = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData }, key, bytes);
    return { iv: Array.from(iv), ct: Array.from(new Uint8Array(cipher)) };
}

export async function unwrapDevice(record, context) {
    const key = await deviceKey(false);
    const additionalData = new TextEncoder().encode(context);
    const iv = new Uint8Array(record.iv);
    return new Uint8Array(await crypto.subtle.decrypt({ name: 'AES-GCM', iv, additionalData }, key, new Uint8Array(record.ct)));
}
