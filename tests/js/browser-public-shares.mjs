import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';

export async function checkPublicShares({ browser, page, visit, baseURL, png, guardContext, note, errors }) {
    const albumLink = await page.evaluate(async () => {
        const gallery = window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]'));
        const photo = gallery.index.photos.find(item => item.thumbRef);
        gallery.openShare({ name: 'Browser test album', photoIds: [photo.id] });
        await gallery.createShare();
        return gallery.share.link;
    });
    assert(albumLink, 'The gallery share must exist');

    await visit('/files');
    const stored = page.waitForResponse(r => r.url().endsWith('/files/store') && r.request().method() === 'PUT');
    await page.locator('input[type=file][multiple]').first().setInputFiles({
        name: note + '-public.png', mimeType: 'image/png', buffer: Buffer.from(png, 'base64'),
    });
    assert((await stored).ok());
    await page.waitForFunction(name => window.LLFilesStore.data?.files.some(item => item.name === name), note + '-public.png');
    const password = randomBytes(16).toString('hex');
    const fileLink = await page.evaluate(async ({ name, password }) => {
        const files = window.Alpine.$data(document.querySelector('[x-data^="vaultFiles"]'));
        const file = files.manifest.files.find(item => item.name === name);
        files.openShare({ ...file, kind: 'file' });
        files.share.password = password;
        await files.createShare();
        return files.share.link;
    }, { name: note + '-public.png', password });
    assert(fileLink, 'The protected file share must exist');

    const context = await browser.newContext({ baseURL, serviceWorkers: 'block' });
    try {
        await guardContext(context);
        const share = await context.newPage();
        share.setDefaultTimeout(15000);
        share.on('pageerror', error => errors.push('Public share: ' + error.message));
        share.on('console', message => {
            if (message.type() === 'warning' && message.text().includes('Alpine')) errors.push(message.text());
        });
        await share.addInitScript(() => {
            window.cspViolations = [];
            document.addEventListener('securitypolicyviolation', event => {
                window.cspViolations.push([event.effectiveDirective, event.blockedURI]);
            });
        });
        const open = async link => {
            const response = await share.goto(link);
            assert(response.ok());
            assert.match((await response.headerValue('content-security-policy')), /(?:^|; )script-src 'self' 'wasm-unsafe-eval'(?:;|$)/);
        };

        await open(albumLink);
        await share.getByText('Browser test album', { exact: true }).waitFor();
        const thumbnail = share.locator('main img').first();
        await thumbnail.waitFor();
        await thumbnail.click();
        await share.locator('[role="dialog"] img').waitFor();
        await share.waitForFunction(() => document.querySelector('[role="dialog"]').contains(document.activeElement));
        await share.keyboard.press('Escape');
        await share.locator('[role="dialog"]').waitFor({ state: 'hidden' });
        assert.deepEqual(await share.evaluate(() => window.cspViolations), []);

        await open(fileLink);
        await share.locator('input[type="password"]').fill('wrong password');
        await share.locator('form button[type="submit"]').click();
        await share.locator('form p[x-show="error"]').waitFor();
        await share.locator('input[type="password"]').fill(password);
        await share.locator('form button[type="submit"]').click();
        await share.getByRole('button', { name: new RegExp(note + '-public') }).click();
        await share.locator('[role="dialog"] img').waitFor();
        await share.waitForFunction(() => document.querySelector('[role="dialog"]').contains(document.activeElement));
        await share.keyboard.press('Escape');
        await share.locator('[role="dialog"]').waitFor({ state: 'hidden' });
        assert.deepEqual(await share.evaluate(() => window.cspViolations), []);
    } finally {
        await context.close();
    }
}
