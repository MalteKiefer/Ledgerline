// Older builds cached searchable plaintext (including body text) in IndexedDB.
// The server already retains authenticated, sealed envelopes for fast reloads.
export function discardLegacyMailCache() {
    try { globalThis.indexedDB?.deleteDatabase('ll-mail'); } catch { /* IndexedDB unavailable */ }
}
