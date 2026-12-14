import { afterEach, beforeAll, beforeEach, expect, it, vi } from 'vitest';
import { Vault } from '../vault';
import files from '../components/files';
import invoices from '../components/invoices';
import { saveBlobAs } from '../shared/dom';
import { ocrImage } from '../shared/ocr';

vi.mock('../shared/dom', async original => ({ ...await original(), saveBlobAs: vi.fn() }));

const paperless = { confirm: 'plaintext', fallback: 'download', saved: 'saved', failed: 'failed' };
let writable, ask, row, docs, receipts, encrypted;
const content = 'Private receipt 123456';

beforeAll(async () => { await Vault.ready(); });
beforeEach(async () => {
    Vault.vk = crypto.getRandomValues(new Uint8Array(32));
    encrypted = await Vault.encryptFile(new File([content], 'private.pdf'));
    row = { kind: 'file', name: 'private.pdf', mime: 'application/pdf', blob: 'opaque', encFileKey: encrypted.encFileKey };
    writable = { write: vi.fn(), close: vi.fn(), abort: vi.fn() };
    ask = vi.fn(async () => true);
    vi.stubGlobal('window', Object.assign(new EventTarget(), {
        Vault, llToast: vi.fn(), LLFilesStore: { touch: vi.fn() },
        showSaveFilePicker: vi.fn(async () => ({ createWritable: async () => writable })),
    }));
    vi.stubGlobal('fetch', vi.fn(async () => new Response(encrypted.blob)));
    const $store = { vault: { unlocked: true }, confirm: { ask } };
    docs = Object.assign(files({ rawBase: '/files' }, { paperless }), { $store, state: 'ready' });
    receipts = Object.assign(invoices({ rawBase: '/receipts' }, { paperless }), { $store });
});
afterEach(() => {
    Vault.vk = null;
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

it('requires a separate confirmation and destination for each personal file and receipt', async () => {
    await docs.exportDocument(row);
    await receipts.exportReceipt({ ...row, key: row.encFileKey });
    expect(ask.mock.calls).toEqual([['plaintext'], ['plaintext']]);
    expect(window.showSaveFilePicker).toHaveBeenCalledTimes(2);
    expect(fetch.mock.calls.map(([url, opts]) => [url, opts.method || 'GET'])).toEqual([
        ['/files/opaque', 'GET'], ['/receipts/opaque', 'GET'],
    ]);
    expect(writable.write.mock.calls.map(([data]) => new TextDecoder().decode(data))).toEqual([content, content]);
    expect(writable.close).toHaveBeenCalledTimes(2);
    expect(window.llToast.mock.calls).toEqual([['saved'], ['saved']]);
    expect(saveBlobAs).not.toHaveBeenCalled();
});

it('does not open shared documents or read anything after refusal or picker cancellation', async () => {
    await docs.exportDocument({ ...row, sharedVaultId: 'other' });
    expect(ask).not.toHaveBeenCalled();
    ask.mockResolvedValueOnce(false);
    await docs.exportDocument(row);
    expect(window.showSaveFilePicker).not.toHaveBeenCalled();
    window.showSaveFilePicker.mockRejectedValueOnce(new DOMException('Cancel', 'AbortError'));
    await docs.exportDocument(row);
    expect(fetch).not.toHaveBeenCalled();
    expect(saveBlobAs).not.toHaveBeenCalled();
    expect(window.llToast).not.toHaveBeenCalled();
});

it('aborts on damaged ciphertext and on vault lock before committing the destination', async () => {
    fetch.mockResolvedValueOnce(new Response(encrypted.blob.slice(0, 30)));
    await docs.exportDocument(row);
    expect(window.llToast.mock.calls).toEqual([['failed']]);
    writable.write.mockImplementationOnce(() => window.dispatchEvent(new Event('ledgerline-vault-lock')));
    await docs.exportDocument(row);
    expect(writable.abort).toHaveBeenCalledTimes(2);
    expect(writable.close).not.toHaveBeenCalled();
    expect(window.llToast).not.toHaveBeenCalledWith('saved');
    expect(saveBlobAs).not.toHaveBeenCalled();
});

it('only offers the normal download under a separate warning on unsupported browsers', async () => {
    delete window.showSaveFilePicker;
    ask.mockResolvedValueOnce(false);
    await docs.exportDocument(row);
    expect(fetch).not.toHaveBeenCalled();
    await docs.exportDocument(row);
    expect(ask.mock.calls).toEqual([['download'], ['download']]);
    expect(saveBlobAs).toHaveBeenCalledTimes(1);
    expect(new TextDecoder().decode(saveBlobAs.mock.calls[0][0])).toBe(content);
});

it('rejects OCR URL inputs and preserves existing indexes on extraction failure', async () => {
    await expect(ocrImage('https://invalid.example/document')).rejects.toThrow('local image');
    expect(fetch).not.toHaveBeenCalled();
    docs._extractText = vi.fn().mockRejectedValue(new Error('Worker failed'));
    const indexed = { ...row, textRef: 'previous', textKey: 'key' };
    await docs.indexFile(indexed);
    await docs.indexFile(row);
    expect(docs._extractText).toHaveBeenCalledTimes(2);
    expect(indexed).toMatchObject({ textRef: 'previous', textKey: 'key' });
    expect(row.textSkip).toBeFalsy();
    expect(window.LLFilesStore.touch).not.toHaveBeenCalled();
});

it('does not replace receipt analysis or report success for a blank file', async () => {
    encrypted = await Vault.encryptFile(new File(['   '], 'blank.txt'));
    const r = { blob: 'opaque', key: encrypted.encFileKey, name: 'blank.txt', mime: 'text/plain', ocr: 'previous' };
    expect(await receipts.reanalyzeReceipt({ r })).toBe(false);
    expect(r.ocr).toBe('previous');
    expect(window.llToast).toHaveBeenCalledWith('Could not read the file.');
});
