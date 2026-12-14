import { afterEach, expect, it, vi } from 'vitest';
import { unzipSync, strFromU8 } from 'fflate';
import { collectSubtree, folderArchive } from '../components/files-subtree';
import passwords from '../components/passwords';
import { buildBitwardenJson, decryptExport, encryptExport } from '../shared/vault-export';
import calendar from '../components/calendar';
import mail from '../components/mail-archive';
import contacts from '../components/contacts';
import bookmarks from '../components/bookmarks';
import gallery from '../components/gallery';
import { fetchBlobBuffer } from '../shared/blob-io';
import { saveBlobAs } from '../shared/dom';
import { csvRows } from '../shared/health-metrics';

vi.mock('../shared/dom', async original => ({ ...await original(), saveBlobAs: vi.fn() }));
vi.mock('../shared/mail-import', () => ({ sealEml: vi.fn(() => 'sealed') }));
afterEach(() => { vi.unstubAllGlobals(); vi.clearAllMocks(); });

it('exports originals into their folder without trash or path traversal', async () => {
    const tree = { folders: [{ id: 'a', name: 'Root', parent: null }],
        files: ['one', 'two', 'removed'].map(name => ({ name, folder: 'a', trashed: name === 'removed', size: 3 })) };
    const read = f => new TextEncoder().encode(f.name);
    const files = unzipSync(await folderArchive(tree, read));
    expect(strFromU8(files['Root/one'])).toBe('one');
    expect(strFromU8(files['Root/two'])).toBe('two');
    expect(files['Root/removed']).toBeUndefined();
    tree.files[0].name = '../one';
    await expect(folderArchive(tree, read)).rejects.toThrow();
});

it('can export root and nested private originals without sharing information', async () => {
    const folders = [{ id: 'my-folder', name: 'Root', parent: null, share: 'link' }];
    const files = [{ id: 'top', name: 'top.txt', folder: null, size: 1 }, { id: 'child', name: 'child.txt', folder: 'my-folder', size: 1, share: 'link' }];
    const tree = collectSubtree(folders, files, null);
    expect(tree.folders[0]).not.toHaveProperty('share');
    expect(tree.files[1]).not.toHaveProperty('share');
    expect(Object.keys(unzipSync(await folderArchive(tree, () => Uint8Array.of(1))))).toEqual(['Root/', 'top.txt', 'Root/child.txt']);
});

it('imports eligible password exports in a new vault without opening extra network requests', { timeout: 20000 }, async () => {
    vi.stubGlobal('window', {});
    const format = 'ledgerline_encrypted';
    const defaultFolder = { id: 'dest', name: 'Destination' };
    const exportPassphrase = 'local distinct export passphrase';
    const login = { type: 1, name: 'Example', login: { username: 'name', password: 'pass' } };
    const flush = vi.fn().mockResolvedValue(true);
    const page = Object.assign(passwords(), {
        items: [], folders: [defaultFolder], $store: { vault: { unlocked: true } },
        _save: vi.fn(), _store: () => ({ flush }), _importIcons: vi.fn(),
    });
    const importEncrypted = async (item, passphrase) => {
        const envelope = await encryptExport(JSON.stringify({ items: [item] }), exportPassphrase);
        page.openImport();
        page.importFormat = format;
        page.importPassphrase = passphrase;
        await page.importFile({ target: { files: [new File([envelope], 'portable.json')] } });
        expect(page.importPassphrase).toBe('');
    };

    await importEncrypted(login, exportPassphrase);
    expect(page.importResult).toEqual({ ok: true, count: 1 });
    expect(page.items[0]).toMatchObject({ title: 'Example', folder: 'dest', fields: { username: 'name', password: 'pass' } });
    expect(flush).toHaveBeenCalledOnce();
    expect(page._importIcons).not.toHaveBeenCalled();

    await importEncrypted(login, 'different passphrase');
    expect(page.items).toHaveLength(1);
    expect(page.importResult.ok).toBe(false);

    await importEncrypted({ ...login, login: { ...login.login, fido2Credentials: [{}] } }, exportPassphrase);
    expect(page.items).toHaveLength(1);
    expect(page.importResult.unsupported).toBe(true);
    expect(flush).toHaveBeenCalledOnce();
});

it('can opt in to an encrypted password transfer without changing the existing full export', { timeout: 20000 }, async () => {
    vi.stubGlobal('window', {});
    const login = { id: 'login', type: 'login', title: 'Example', fields: { username: 'name', password: 'pass' } };
    const passkey = { id: 'key', type: 'login', title: 'With passkey', fields: { passkeys: [{ credentialId: 'private' }] } };
    const server = { id: 'server', type: 'server', title: 'Server', fields: { host: 'local' } };
    const items = [login, passkey, server, { ...login, id: 'trashed', trashed: true }];
    const passphrase = 'a distinct transfer passphrase';
    const page = Object.assign(passwords({}, { exportTransferEmpty: 'Nothing portable' }), {
        items, $store: { vault: { unlocked: true } },
    });

    page.openExport();
    expect(page.exportTransferOnly).toBe(false);
    page.exportPassphrase = passphrase;
    await page.exportEncrypted();
    const [fullEnvelope, fullFilename] = saveBlobAs.mock.calls[0];
    expect(fullFilename).toMatch(/^ledgerline-export-enc-/);
    expect(JSON.parse(await decryptExport(fullEnvelope, passphrase))).toEqual(buildBitwardenJson(items, []));

    page.exportTransferOnly = true;
    expect(page.exportTransferCounts).toEqual({ included: 1, omitted: 2 });
    page.exportPassphrase = passphrase;
    await page.exportEncrypted();
    const [envelope, filename] = saveBlobAs.mock.calls[1];
    expect(filename).toMatch(/^ledgerline-transfer-enc-/);
    const eligible = JSON.parse(await decryptExport(envelope, passphrase));
    expect(eligible.items.map(item => item.name)).toEqual(['Example']);

    const flush = vi.fn().mockResolvedValue(true);
    const destination = Object.assign(passwords(), {
        folders: [{ id: 'destination', name: 'Destination' }],
        $store: { vault: { unlocked: true } }, _save: vi.fn(), _store: () => ({ flush }),
    });
    destination.openImport();
    destination.importFormat = 'ledgerline_encrypted';
    destination.importPassphrase = passphrase;
    await destination.importFile({ target: { files: [new File([envelope], filename)] } });
    expect(destination.importResult).toEqual({ ok: true, count: 1 });
    expect(destination.items[0].fields.password).toBe('pass');

    page.items = [passkey, server];
    page.exportPassphrase = passphrase;
    await page.exportEncrypted();
    expect(page.exportTransferCounts).toEqual({ included: 0, omitted: 2 });
    expect(page.exportError).toBe('Nothing portable');
    expect(saveBlobAs).toHaveBeenCalledTimes(2);
});

it('never saves a partial gallery download and names every verified original uniquely', async () => {
    const llToast = vi.fn();
    vi.stubGlobal('window', { llToast });
    const read = vi.fn().mockResolvedValueOnce(Uint8Array.of(1)).mockRejectedValueOnce(new Error('Unavailable'));
    const photo = (id, name) => ({ id, name, size: 1, mime: 'image/png', originalRef: id, originalKey: 'key' });
    const page = Object.assign(gallery({}, { downloadFailed: 'Failed', zipLimit: 'Limit' }), {
        selected: ['one', 'two'], index: { photos: [photo('one', 'lake.png'), photo('two', 'LAKE.png')] },
        _decryptBlob: read, $store: { vault: { unlocked: true } },
    });

    await page.bulkDownload();
    expect(page.downloadDone).toBe(1);
    expect(page.downloadTotal).toBe(2);
    expect(page.downloadBusy).toBe(false);
    expect(llToast).toHaveBeenCalledWith('Failed');
    expect(saveBlobAs).not.toHaveBeenCalled();

    read.mockResolvedValue(Uint8Array.of(2));
    await page.bulkDownload();
    expect(read).toHaveBeenCalledTimes(4);
    expect(page.downloadDone).toBe(2);
    expect(saveBlobAs).toHaveBeenCalledOnce();
    expect(saveBlobAs.mock.calls[0].slice(1)).toEqual(['fotos-2.zip', 'application/zip']);
    expect(Object.keys(unzipSync(saveBlobAs.mock.calls[0][0]))).toEqual(['lake.png', 'LAKE (2).png']);

    saveBlobAs.mockClear();
    page.index.photos[1].size = 128 * 1024 * 1024;
    await page.bulkDownload();
    expect(read).toHaveBeenCalledTimes(4);
    expect(llToast).toHaveBeenLastCalledWith('Limit');
    expect(saveBlobAs).not.toHaveBeenCalled();

    page.index.photos.pop();
    await page.bulkDownload();
    expect(llToast).toHaveBeenLastCalledWith('Failed');
    expect(saveBlobAs).not.toHaveBeenCalled();
});

it('confirms the original index commit before showing a finished gallery upload', async () => {
    let finish;
    const committed = new Promise(resolve => { finish = resolve; });
    const store = {
        degraded: false,
        newId: () => 'photo',
        touch: vi.fn(),
        flush: vi.fn(() => committed),
    };
    vi.stubGlobal('window', { LLGalleryStore: store, Vault: { encryptFile: async () => ({ blob: new Blob(['e']), encFileKey: 'key' }) } });
    const page = Object.assign(gallery(), {
        state: 'ready',
        _fileSig: async () => 'sig',
        _uploadBlob: async () => 'original',
        _padBlob: async value => value,
        _deriveOnDevice: vi.fn(),
        refreshUsage: vi.fn(),
        runPipeline: vi.fn(),
    });

    const promise = page.upload([new File(['one'], 'lake.png', { type: 'image/png' })]);
    await vi.waitFor(() => expect(store.flush).toHaveBeenCalledOnce());
    expect(page.index.photos[0]).toMatchObject({ originalRef: 'original', thumbPending: true, scanPending: { faces: false } });
    expect(page.uploads[0].state).toBe('uploading');
    expect(page._deriveOnDevice).not.toHaveBeenCalled();
    finish(true);
    await promise;
    expect(page._deriveOnDevice).toHaveBeenCalledOnce();
    expect(page.uploads[0].state).toBe('done');
});

it('passes persisted scan scopes to the resumed pipeline without enabling face scanning', async () => {
    const store = { degraded: false, touch: vi.fn(), flush: vi.fn().mockResolvedValue(true) };
    vi.stubGlobal('window', { LLGalleryStore: store });
    const request = { id: 'existing', faces: false, limit: 1 };
    const older = { id: 'old', created: '2026-01-01', scanPending: request };
    const newer = { id: 'new', created: '2026-02-01' };
    const page = Object.assign(gallery(), {
        state: 'ready',
        index: { photos: [older, newer] },
        runBacklog: vi.fn(),
        scanFaces: vi.fn(),
        scanDuplicates: vi.fn().mockResolvedValue(true),
    });

    await page.runPipeline();
    expect(page.scanFaces).not.toHaveBeenCalled();
    expect(page.scanDuplicates).toHaveBeenCalledExactlyOnceWith([newer]);
    expect(older.scanPending).toBeUndefined();
    expect(store.flush).toHaveBeenCalledOnce();
});

it('keeps queued scans when face inference or duplicate metadata are incomplete', async () => {
    const store = { touch: vi.fn(), flush: vi.fn().mockResolvedValue(true) };
    vi.stubGlobal('window', { LLGalleryStore: store });
    const request = { id: 'pending', faces: true, limit: 0 };
    const photo = { id: 'old', created: '2026-01-01', scanPending: request };
    const page = Object.assign(gallery(), {
        state: 'ready',
        index: { photos: [photo] },
        runBacklog: vi.fn(),
        scanFaces: vi.fn().mockResolvedValueOnce(false).mockResolvedValue(true),
        scanDuplicates: vi.fn().mockResolvedValueOnce(false).mockResolvedValue(true),
    });
    await page.runPipeline();
    expect(page.scanDuplicates).not.toHaveBeenCalled();
    expect(photo.scanPending).toEqual(request);
    await page.runPipeline();
    expect(photo.scanPending).toEqual(request);
    expect(store.flush).not.toHaveBeenCalled();
    await page.runPipeline();
    expect(photo.scanPending).toBeUndefined();
    expect(store.flush).toHaveBeenCalledOnce();
});

it('cancels a bounded blob response when actual streamed bytes exceed the limit', async () => {
    const cancel = vi.fn();
    const response = new Response(new ReadableStream({
        start(controller) { controller.enqueue(Uint8Array.of(1, 2)); },
        cancel,
    }));
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response));
    await expect(fetchBlobBuffer('/raw/one', 1)).rejects.toThrow('archive limit');
    expect(cancel).toHaveBeenCalledOnce();
});

it('refreshes matching ICS UIDs only after approval and within the selected calendar', async () => {
    vi.stubGlobal('window', {});
    const ask = vi.fn().mockResolvedValueOnce(false).mockResolvedValue(true);
    const page = Object.assign(calendar({ updateEvents: ':n' }), { state: 'ready', _save: vi.fn(), _queueRemSync: vi.fn(),
        calendars: [{ id: 'a', name: 'A' }, { id: 'b', name: 'B' }], $store: { confirm: { ask } } });
    const importTitle = title => page.importIcs([new Blob([['BEGIN:VCALENDAR','BEGIN:VEVENT','UID:xyz','DTSTART:20260708T150000Z','SUMMARY:' + title,'END:VEVENT','END:VCALENDAR'].join('\r\n')])]);
    const conflicting = ['first', 'second'].map(title => new Blob([['BEGIN:VCALENDAR','BEGIN:VEVENT','UID:xyz','DTSTART:20260708T150000Z','SUMMARY:' + title,'END:VEVENT','END:VCALENDAR'].join('\r\n')]));
    const noId = new Blob([['BEGIN:VCALENDAR','BEGIN:VEVENT','DTSTART:20260708T150000Z','SUMMARY:Same','END:VEVENT','END:VCALENDAR'].join('\r\n')]);
    await page.importIcs([noId, noId]);
    expect(page.events).toHaveLength(0);
    await page.importIcs(conflicting);
    expect(page.events).toHaveLength(0);
    await importTitle('one');
    await importTitle('discard');
    expect(page.events[0].title).toBe('one');
    await importTitle('updated');
    page.transferCal = 'b';
    await importTitle('two');
    expect(page.events.map(e => e.title)).toEqual(['updated', 'two']);
    page.exportIcs('b');
    expect(saveBlobAs.mock.calls[0][0]).toContain('SUMMARY:two');
    expect(saveBlobAs.mock.calls[0][0]).not.toContain('updated');
});

it('separates failed and pending files when an import stops', async () => {
    vi.stubGlobal('window', {});
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce({ ok: true, json: () => ({ id: 1 }) })
        .mockResolvedValueOnce({ ok: true, json: () => ({ duplicate: true }) }).mockResolvedValue({ status: 419 }));
    const page = mail({ importSummary: ':added :duplicates :failed :pending' });
    page.$store = { vault: { unlocked: true } };
    page.load = vi.fn();
    const files = Array.from({ length: 10 }, (_, n) => new File([], n + '.eml'));
    await page.importMail({ files });
    expect(page.importResult).toBe('1 1 1 7');
    expect(page.failedFiles[0].name).toBe('2.eml');
    expect(page.pendingFiles[0].name).toBe('3.eml');
});

it('uses a single calendar expansion for the week grid and reports malformed events', async () => {
    const llToast = vi.fn();
    vi.stubGlobal('window', { llToast });
    const page = Object.assign(calendar({ importSummary: ':added :updated :ignored' }), {
        state: 'ready', view: 'week', anchorIso: '2026-07-08',
        _save: vi.fn(), _queueRemSync: vi.fn(),
        calendars: [{ id: 'target', name: 'Target' }],
    });
    const file = new Blob([['BEGIN:VCALENDAR',
        'BEGIN:VEVENT','UID:working','DTSTART:20260708T063000','DTEND:20260708T213000','SUMMARY:Valid','END:VEVENT',
        'BEGIN:VEVENT','UID:missing','END:VEVENT','END:VCALENDAR'].join('\r\n')]);
    await page.importIcs([file]);
    expect(llToast).toHaveBeenLastCalledWith('1 0 1');
    const expand = vi.spyOn(page, '_expandRange');
    const schedule = page.gridSchedule();
    expect(expand).toHaveBeenCalledOnce();
    expect(schedule.hours[0]).toBe(6);
    expect(schedule.hours.at(-1)).toBe(21);
    expect(schedule.byDay['2026-07-08'].timed).toHaveLength(1);
    expect(page.eventStyle(schedule.byDay['2026-07-08'].timed[0], schedule.lo).top).toBe('24px');
    expect(expand).toHaveBeenCalledOnce();
});

it('carries owner archive cursors for older mail ranges and discards a locked response', async () => {
    const output = (id, next) => ({ ok: true, json: async () => ({ data: [{ id }], meta: { next_cursor: next } }) });
    const fetch = vi.fn().mockResolvedValueOnce(output('newest', 'older')).mockResolvedValueOnce(output('oldest', null));
    vi.stubGlobal('fetch', fetch);
    const page = mail({ messagesUrl: '/mail/messages' });
    page.$store = { vault: { unlocked: true } };
    page.fAccount = '25';
    expect((await page.fetchLedger(0)).rows.map(row => row.id)).toEqual(['newest','oldest']);
    expect(fetch.mock.calls.map(([url]) => url)).toEqual([
        '/mail/messages?cursor_paging=1&per_page=1000&account_id=25',
        '/mail/messages?cursor_paging=1&per_page=1000&account_id=25&cursor=older',
    ]);
    page.ledgerStarts = [null, 'first-window'];
    page.ledgerWindow = 1;
    page.nextLedgerCursor = 'second-window';
    page.load = vi.fn();
    page.olderLedger();
    page.newerLedger();
    expect(page.load.mock.calls).toEqual([[2, 'second-window'], [0]]);
});

it('compares contact changes before updating the matching UID', async () => {
    vi.stubGlobal('window', { LLModuleStore: { contacts: { newId: () => 'id' } } });
    const ask = vi.fn().mockResolvedValue(true);
    const page = Object.assign(contacts({}, { imported: ':n :same :changed :updated' }), { state: 'ready', _save: vi.fn(), $store: { confirm: { ask } } });
    const add = phone => page.importFile({ target: { files: [new Blob([['BEGIN:VCARD','VERSION:3.0','UID:test','FN:Alex','TEL:' + phone,'END:VCARD'].join('\r\n')])] } });
    await add('123');
    await add('123');
    expect(ask).not.toHaveBeenCalled();
    await add('456');
    expect(ask).toHaveBeenCalledWith(expect.stringContaining('456'));
    expect(page.contacts).toHaveLength(1);
    expect(JSON.stringify(page.contacts[0].phones)).toContain('456');
});

it('exports nested bookmarks as inert text and excludes unsafe URLs', () => {
    const page = bookmarks();
    page.folders = [{ id: 'a', name: 'A' }, { id: 'b', parentId: 'a', name: 'B' }];
    page.bookmarks = [{ folderId: 'b', title: '<name>', url: 'https://example.test' }, { url: 'javascript:void(0)' }];
    page.exportHtml();
    const html = saveBlobAs.mock.calls[0][0];
    expect(html).toMatch(/<H3>A.*<H3>B.*&lt;name&gt;/s);
    expect(html).not.toContain('javascript:');
});

it('exports all measurement types in chronological order with units', () => {
    const rows = csvRows([{ ts: '2026-01-02', metric: 'weight', v: 70 }, { ts: '2026-01-01', metric: 'pulse', v: 75 }], 'all', {});
    expect(rows.map(row => row[0])).toEqual(['metric', 'pulse', 'weight']);
    expect(rows[2][5]).toBe('kg');
});

it('retries the original track without replacing the existing track', async () => {
    vi.stubGlobal('window', { LLModuleStore: { explore: { newId: () => 'one' } } });
    const explore = (await import('../components/explore')).default;
    const upload = vi.fn().mockRejectedValueOnce(new Error()).mockResolvedValue({ id: 'blob', key: 'key' });
    const page = Object.assign(explore(), { state: 'ready', _save: vi.fn(), _sealRaw: upload });
    const file = new File(['<gpx><trk><trkseg><trkpt lat="0" lon="0"></trkpt><trkpt lat="1" lon="1"></trkpt></trkseg></trk></gpx>'], 'trip.gpx');
    await page._importOne(file);
    expect(page.tracks[0].rawBlobId).toBeNull();
    page.tracks[0].name = 'Renamed';
    await page._importOne(file);
    await page._importOne(file);
    expect(page.tracks).toHaveLength(1);
    expect(page.tracks[0]).toMatchObject({ name: 'Renamed', rawBlobId: 'blob' });
    expect(upload).toHaveBeenCalledTimes(2);
});

it('names invoice drafts after each invoice without marking either sent', async () => {
    vi.stubGlobal('window', { llToast: vi.fn(), addEventListener: vi.fn() });
    const invoices = (await import('../components/invoices')).default;
    const page = Object.assign(invoices(), { $store: { vault: { unlocked: true } }, _invoicePdfBlob: () => new Blob(['pdf']) });
    for (const number of ['2026/01', '2026/02']) {
        const invoice = { number, status: 'draft' };
        Object.assign(page, { _mailInv: invoice, mailTo: 'a@example.test', mailSubject: 'Test', mailOpen: true });
        await page.downloadMailDraft();
        expect(invoice.status).toBe('draft');
    }
    expect(saveBlobAs.mock.calls.map(c => c[1])).toEqual(['invoice-2026_01.eml', 'invoice-2026_02.eml']);
});
