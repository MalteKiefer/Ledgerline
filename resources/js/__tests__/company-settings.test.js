import { afterEach, describe, expect, it, vi } from 'vitest';
import companySettings, { companyProfile, localLogo } from '../components/company-settings';
import { makeStore } from '../shared/module-store';
import { invoiceDraft } from '../shared/invoice-draft';
import { parseMessage } from '../shared/mime';

afterEach(() => vi.unstubAllGlobals());

describe('private invoice settings', () => {
    it('saves the profile and logo only inside the sealed company manifest, then clears on lock', async () => {
        const company = makeStore('company', () => ({ v: 3, profile: {} }));
        const sealManifest = vi.fn(() => 'opaque');
        const fetch = vi.fn()
            .mockResolvedValueOnce(Response.json({ version: 0, ciphertext: null }))
            .mockResolvedValueOnce(Response.json({ version: 1 }));
        vi.stubGlobal('fetch', fetch);
        vi.stubGlobal('document', { querySelector: () => null });
        vi.stubGlobal('window', {
            Vault: { sealManifest }, LLModuleStore: { company },
            LLInvoicesStore: { loaded: true, data: { invoices: [] }, reset: vi.fn() },
        });
        const editor = companySettings();
        editor.$store = { vault: { ready: true, unlocked: true } };
        await editor.load();
        const logo = 'data:image/png;base64,QUJD';
        Object.assign(editor.profile, { name: 'Private GmbH', iban: 'DE1234', logo });
        await editor.save();
        expect(editor.status).toBe('saved');
        expect(sealManifest).toHaveBeenCalledWith({ scope: 'module/company', data: { v: 3, profile: editor.profile } });
        const [url, put] = fetch.mock.calls[1];
        expect(url).toBe('/store/company');
        expect(JSON.parse(put.body)).toEqual({ version: 0, ciphertext: 'opaque' });
        editor.$store.vault.unlocked = false;
        await editor.load();
        expect(editor.state).toBe('locked');
        expect(editor.profile).toEqual(companyProfile());
        expect(company.data).toBeNull();
    });

    it('refuses remote or active logo references', () => {
        expect(localLogo('https://example.test/logo.png')).toBe('');
        expect(localLogo('data:image/svg+xml;base64,QUJD')).toBe('');
        expect(companyProfile({ accent: 'url(https://example.test/)' }).accent).toBe('#111827');
    });

    it('exports a local draft with Unicode text and an intact PDF', async () => {
        const pdf = new Uint8Array(512).map((_, i) => i % 256);
        const subject = 'Rechnung über zwölf Brötchen';
        const draft = invoiceDraft('client@example.test', subject, 'Vielen Dank für Ihren Auftrag.', pdf);
        const message = parseMessage(await draft.text());
        expect(message.envelope.subject).toBe(subject);
        expect(message.envelope.to).toBe('client@example.test');
        expect(message.textBody).toContain('Vielen Dank für Ihren Auftrag.');
        expect(message.attachments[0].bytes).toEqual(pdf);
        expect(() => invoiceDraft('a@b.test\r\nCc: c@d.test', '', '', pdf)).toThrow();
    });
});
