import { saveBlobAs } from './dom';

// One explicit export per gesture. The browser owns destination selection and
// overwrite confirmation. Never retain a handle or retry a cancelled picker.
export async function exportToPaperless({ file, labels, confirm, unlocked, read, stream }) {
    if (! unlocked()) return;
    const controller = new AbortController();
    const lock = () => controller.abort();
    window.addEventListener('ledgerline-vault-lock', lock);
    const allowed = () => ! controller.signal.aborted && unlocked();
    let writable;
    try {
        const picker = typeof window.showSaveFilePicker === 'function';
        if (! await confirm(picker ? labels.confirm : labels.fallback) || ! allowed()) return;
        const name = (file.name || 'document').replace(/[\\/]/g, '_');
        if (! picker) {
            const bytes = await read();
            if (allowed()) saveBlobAs(bytes, name, file.mime);
            return;
        }
        // Choose before fetching ciphertext so transient user activation is valid.
        const handle = await window.showSaveFilePicker({ suggestedName: name });
        if (! allowed()) return;
        writable = await handle.createWritable();
        if (! allowed()) return;
        if (stream) {
            await stream(writable, controller.signal);
        } else {
            const bytes = await read();
            if (! allowed()) return;
            await writable.write(bytes);
        }
        if (! allowed()) return;
        await writable.close();
        writable = null;
        window.llToast?.(labels.saved);
    } catch (error) {
        if (allowed() && error?.name !== 'AbortError') window.llToast?.(labels.failed);
    } finally {
        window.removeEventListener('ledgerline-vault-lock', lock);
        if (writable) {
            try { await writable.abort(); } catch { /* Already closed or aborted. */ }
        }
    }
}
