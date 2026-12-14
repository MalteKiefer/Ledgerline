import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';

const archivePanel = '[data-ll-feature="accountTransfer"]';

async function signIn(browser, baseURL, email, password, phrase, secrets, guardContext, errors) {
    const context = await browser.newContext({ baseURL, serviceWorkers: 'block', acceptDownloads: true });
    await guardContext(context);
    const page = await context.newPage();
    page.setDefaultTimeout(30000);
    page.on('pageerror', () => errors.push('Account transfer browser script error'));
    page.on('response', response => {
        if (response.status() >= 400) errors.push('Account transfer HTTP ' + response.status());
    });
    context.on('request', request => {
        if (request.postDataBuffer()?.includes(Buffer.from('89504e470d0a1a0a', 'hex'))) {
            errors.push('Plain photo bytes sent in a request');
        }
    });
    await page.goto('/login', { waitUntil: 'load' });
    await page.fill('#email', email);
    await page.fill('#password', password);
    await page.click('button[type=submit]');
    await page.waitForURL('**/dashboard');

    const modal = page.locator('[role=dialog]:visible');
    await modal.locator('[x-model=pass]').fill(phrase);
    await modal.locator('[x-model=pass2]').fill(phrase);
    await modal.locator('button').last().click();
    const recoveryCode = (await modal.locator('pre').innerText()).replace(/\s/g, '');
    assert(recoveryCode.length === 64, 'Could not set up a vault for the test account');
    secrets.push(recoveryCode);
    await modal.locator('button').last().click();
    return page;
}

async function openArchive(page, phrase, strictCsp) {
    const response = await page.goto('/profile/export', { waitUntil: 'load' });
    assert(response?.ok(), 'Archive profile could not load');
    if (strictCsp) {
        const csp = response.headers()['content-security-policy'] || '';
        const scripts = csp.split(';').map(directive => directive.trim()).filter(directive => /^script-src(?:-elem|-attr)? /u.test(directive));
        assert(scripts.length && scripts.every(directive => !/'unsafe-(?:eval|inline)'/u.test(directive)), 'Archive profile permits unsafe scripts');
    }
    await page.waitForFunction(() => window.Alpine?.store('vault')?.ready);
    if (!await page.evaluate(() => window.Vault.unlocked())) {
        await page.locator(archivePanel).locator('button').first().click();
        const modal = page.locator('[role=dialog]:visible');
        await modal.locator('[x-model=pass]').fill(phrase);
        await modal.locator('button').last().click();
        await page.waitForFunction(() => window.Vault.unlocked());
    }
    return page.locator(archivePanel);
}

export async function checkAccountTransfer({ browser, baseURL, password, secrets, guardContext, strictCsp = false }) {
    const errors = [];
    const sourcePhrase = randomBytes(24).toString('hex');
    const destinationPhrase = randomBytes(24).toString('hex');
    const archivePhrase = randomBytes(24).toString('hex');
    const note = randomBytes(24).toString('hex');
    secrets.push(sourcePhrase, destinationPhrase, archivePhrase, note);

    const source = await signIn(browser, baseURL, 'transfer-source@example.test', password, sourcePhrase, secrets, guardContext, errors);
    await source.goto('/notes', { waitUntil: 'load' });
    await source.waitForFunction(() => window.LLNotesStore?.loaded);
    await source.locator('[\\@click="newNote()"]:visible').first().click();
    await source.locator('textarea[x-model="current.content"]:visible').fill(note);
    assert(await source.evaluate(() => window.LLNotesStore.flush()));

    const original = await source.evaluate(async () => {
        const { Vault, LLGalleryStore } = window;
        await LLGalleryStore.load();
        const headers = { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content };
        async function put(bytes) {
            const sealed = Vault.encryptContent(bytes, { name: 'blob.enc', mime: 'application/octet-stream' });
            const form = new FormData();
            form.append('file', sealed.blob, 'blob.enc');
            const response = await fetch('/gallery/upload', { method: 'POST', headers, body: form });
            if (!response.ok) throw new Error('Synthetic gallery upload failed');
            return { ref: (await response.json()).id, key: sealed.encFileKey };
        }
        async function image(color) {
            const canvas = document.createElement('canvas');
            canvas.width = canvas.height = 4;
            const context = canvas.getContext('2d');
            context.fillStyle = color;
            context.fillRect(0, 0, canvas.width, canvas.height);
            const png = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'));
            return new Uint8Array(await png.arrayBuffer());
        }
        const imageBytes = await image('#8a3833');
        const cropBytes = await image('#268e88');
        const photo = await put(imageBytes);
        const crop = await put(cropBytes);
        const metadata = await put(new TextEncoder().encode(JSON.stringify({
            faces: [{ cropRef: crop.ref, cropKey: crop.key }],
        })));
        LLGalleryStore.data.photos.push({
            id: LLGalleryStore.newId(), name: 'Transfer photo', mime: 'image/png',
            originalRef: photo.ref, originalKey: photo.key, metaRef: metadata.ref, metaKey: metadata.key, faceCropRefs: [],
        });
        if (!await LLGalleryStore.flush()) throw new Error('Synthetic gallery save failed');
        return { photoRef: photo.ref, cropRef: crop.ref, imageBytes: [...imageBytes], cropBytes: [...cropBytes] };
    });

    const sourceArchive = await openArchive(source, sourcePhrase, strictCsp);
    const exportForm = sourceArchive.locator('form').first();
    await exportForm.locator('[data-transfer-passphrase]').fill(archivePhrase);
    await exportForm.locator('[data-transfer-confirm]').fill(archivePhrase);
    const download = source.waitForEvent('download');
    await exportForm.locator('button[type=submit]').click();
    const archive = await download;
    const archivePath = await archive.path();
    assert(archivePath && await archive.failure() === null, 'Encrypted download failed');

    const disabled = await browser.newContext({
        baseURL, javaScriptEnabled: false, storageState: await source.context().storageState(),
    });
    try {
        await guardContext(disabled);
        const inert = await disabled.newPage();
        await inert.goto('/profile/export', { waitUntil: 'load' });
        const panel = inert.locator(archivePanel);
        assert.equal(await panel.locator('[name]').count(), 0, 'Transfer controls can enter a native form submission');
        let submissions = 0;
        inert.on('request', () => submissions++);
        const inertExport = panel.locator('form').first();
        await inertExport.locator('[data-transfer-passphrase]').fill(archivePhrase);
        await inertExport.locator('[data-transfer-confirm]').fill(archivePhrase);
        await inertExport.locator('button[type=submit]').click();
        const inertImport = panel.locator('form').last();
        await inertImport.locator('[data-transfer-archive]').setInputFiles(archivePath);
        await inertImport.locator('[data-transfer-passphrase]').fill(archivePhrase);
        await inertImport.locator('[data-transfer-password]').fill(password);
        await inertImport.locator('button[type=submit]').click();
        assert.equal(submissions, 0, 'A transfer form made a request without JavaScript');
    } finally {
        await disabled.close();
    }

    const target = await signIn(browser, baseURL, 'transfer-destination@example.test', password, destinationPhrase, secrets, guardContext, errors);
    const targetArchive = await openArchive(target, destinationPhrase, strictCsp);
    const restoreForm = targetArchive.locator('form').last();
    await restoreForm.locator('[data-transfer-archive]').setInputFiles(archivePath);
    await restoreForm.locator('[data-transfer-passphrase]').fill(archivePhrase);
    await restoreForm.locator('[data-transfer-password]').fill(password);
    await restoreForm.locator('button[type=submit]').click();
    await target.waitForFunction(selector => {
        const panel = document.querySelector(selector);
        return panel.querySelector('[role=status]').textContent === panel.dataset.imported;
    }, archivePanel);

    await target.goto('/notes', { waitUntil: 'load' });
    await target.waitForFunction(content => window.LLNotesStore?.loaded
        && window.LLNotesStore.data.notes.some(item => item.content === content), note);

    const restored = await target.evaluate(async () => {
        const { Vault, LLGalleryStore } = window;
        await LLGalleryStore.load();
        const [photo] = LLGalleryStore.data.photos;
        if (!photo) throw new Error('Restored gallery is missing the photo');
        async function read(ref, key) {
            const response = await fetch('/gallery/raw/' + ref);
            if (!response.ok) throw new Error('Restored gallery object is missing');
            return Vault.decryptFileWith(await response.arrayBuffer(), key, Vault.vk);
        }
        const [face] = JSON.parse(new TextDecoder().decode(await read(photo.metaRef, photo.metaKey))).faces;
        return {
            photoRef: photo.originalRef, cropRef: face.cropRef, cropRefs: photo.faceCropRefs,
            imageBytes: [...await read(photo.originalRef, photo.originalKey)], cropBytes: [...await read(face.cropRef, face.cropKey)],
        };
    });
    assert(restored.photoRef !== original.photoRef && restored.cropRef !== original.cropRef, 'Object IDs were reused');
    assert(restored.cropRefs.length === 1 && restored.cropRefs[0] === restored.cropRef, 'Gallery reconcile would lose the crop');
    assert(Buffer.from(restored.imageBytes).equals(Buffer.from(original.imageBytes)), 'Restored photo bytes differ');
    assert(Buffer.from(restored.cropBytes).equals(Buffer.from(original.cropBytes)), 'Restored crop bytes differ');
    assert.deepEqual(errors, []);
    await source.context().close();
    await target.context().close();
}
