import { createHash } from 'node:crypto';
import { afterEach, expect, it, vi } from 'vitest';
import { localImage, mailFrame, privateHtml } from '../shared/private-html';
import { receiptPreview } from '../shared/receipt-preview';
import mailArchive from '../components/mail-archive';
import notes from '../components/notes';

afterEach(() => vi.unstubAllGlobals());

it('accepts only embedded raster images, never URLs, SVG, or active markup', () => {
    expect(localImage('data:image/jpeg;base64,QQ==')).toBe(true);
    for (const src of ['//host/pixel', 'https://host/tracker', '/api/secret', 'relative.png', 'blob:foo',
        'data:image/svg+xml;base64,QQ==', 'data:image/jpeg;base64,QQ==" onerror="alert(1)']) {
        expect(localImage(src)).toBe(false);
    }
    expect(privateHtml({ isSupported: false }, '<img src="/private">')).toBe('');
});

it('mail frames disallow network access, scripts, base tags and forms', () => {
    const frame = mailFrame('<b>Message</b>');
    expect(frame).toContain("default-src 'none'");
    expect(frame).toContain("script-src 'none'");
    expect(frame).toContain("base-uri 'none'");
    expect(frame).toContain("form-action 'none'");
    expect(frame).toContain('img-src data:;');
    const style = frame.match(/<style>(.+?)<\/style>/)[1];
    const hash = createHash('sha256').update(style).digest('base64');
    expect(frame).toContain(`style-src 'sha256-${hash}'`);
    expect(frame).not.toMatch(/https?:|allow-scripts|unsafe-eval/);
});

it('renders inline raster attachments without granting SVG or arbitrary MIME types access', () => {
    const mail = mailArchive({});
    const html = '<img src="cid:test">';
    const attachment = { bytes: new Uint8Array([65]), contentId: 'test', contentType: 'image/png' };
    expect(mail._resolveCidImages(html, [attachment])).toContain('data:image/png;base64,QQ==');
    for (const contentType of ['image/svg+xml', 'text/html', 'image/png" src="https://host/']) {
        const unsafe = { ...attachment, contentType };
        expect(mail._resolveCidImages(html, [unsafe])).toBe(html);
        expect(mail.canView(unsafe)).toBe(false);
    }
});

it('does not open HTML or SVG as active receipts even if named PDF', () => {
    for (const mime of ['image/svg+xml', 'text/html', 'application/pdf; text/html', 'application/pdf']) {
        const preview = receiptPreview(['content'], { name: 'receipt.pdf', mime });
        URL.revokeObjectURL(preview.url);
        expect(preview.mime).toBe(mime === 'application/pdf' ? mime : 'application/octet-stream');
    }
});

it('drops rendered notes, search terms and pending previews when the vault locks', async () => {
    let lock;
    const store = { loaded: true, data: { notes: [{ id: '1', content: 'private' }] }, reset: vi.fn() };
    vi.stubGlobal('window', { LLNotesStore: store });
    const page = Object.assign(notes(), {
        $store: { vault: { ready: true, unlocked: true } },
        $watch: (_, handler) => { lock = handler; },
        currentId: '1', previewHtml: '<p>private</p>', query: 'secret', tagsValue: 'secret',
    });
    await page._initZk();
    page.schedulePreview();
    page.$store.vault.unlocked = false;
    await lock(false);
    expect(page.current).toBeNull();
    expect(page.previewHtml).toBe('');
    expect(page.query).toBe('');
    expect(page.tagsValue).toBe('');
    expect(store.reset).toHaveBeenCalledOnce();
});
