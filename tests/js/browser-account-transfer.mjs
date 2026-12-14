import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { assertStrictProfile } from './browser-security-settings.mjs';

const archivePanel = '[data-ll-feature="accountTransfer"]';

async function checkPublicLinkHandoff(browser, baseURL, source, target, password, secrets, guardContext, imageBytes) {
    await source.goto('/files');
    await source.waitForFunction(() => window.LLFilesStore?.loaded);
    const name = 'Handoff photo.png';
    const linkPassword = randomBytes(16).toString('hex');
    secrets.push(linkPassword);
    await source.locator('input[type=file][multiple]').first().setInputFiles({
        name, mimeType: 'image/png', buffer: Buffer.from(imageBytes),
    });
    await source.waitForFunction(value => window.LLFilesStore.data?.files.some(item => item.name === value), name);
    const link = await source.evaluate(async ({ name, linkPassword }) => {
        const files = window.Alpine.$data(document.querySelector('[x-data^="vaultFiles"]'));
        const item = files.manifest.files.find(record => record.name === name);
        files.openShare({ ...item, kind: 'file' });
        files.share.password = linkPassword;
        await files.createShare();
        return files.share.link;
    }, { name, linkPassword });
    assert(link, 'The fixture could not publish an encrypted file link');
    const token = new URL(link).pathname.split('/').pop();

    await source.goto('/profile/public-link-transfers');
    const offer = source.locator('form[data-action$="/public-links/' + token + '/offer"]');
    await offer.locator('[data-field=recipient]').fill('transfer-destination@example.test');
    await offer.locator('[data-field=current_password]').fill(password);
    const sent = source.waitForResponse(response => response.url().endsWith('/offer') && response.request().method() === 'POST');
    await offer.locator('button[type=submit]').click();
    assert((await sent).ok(), 'The source account could not offer the link');

    await target.goto('/profile/public-link-transfers');
    const receive = target.locator('form[data-advance]').first();
    await receive.locator('[data-field=current_password]').fill(password);
    const finished = target.waitForResponse(response => response.url().endsWith('/advance') && response.request().method() === 'POST');
    await receive.locator('button[type=submit]').click();
    const result = await finished;
    assert(result.ok() && (await result.json()).state === 'completed', 'The destination account could not accept the link');

    const guest = await browser.newContext({ baseURL, serviceWorkers: 'block' });
    try {
        await guardContext(guest);
        const page = await guest.newPage();
        await page.goto(link);
        await page.locator('input[type=password]').fill(linkPassword);
        await page.locator('form button[type=submit]').click();
        await page.getByRole('button', { name: /Handoff photo/ }).click();
        await page.locator('[role="dialog"] img').waitFor();
    } finally {
        await guest.close();
    }
}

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

async function openArchive(page, phrase) {
    const response = await page.goto('/profile/export', { waitUntil: 'load' });
    assert(response?.ok(), 'Archive profile could not load');
    await assertStrictProfile(response);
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

async function checkSharedOwnership(source, target, password, secrets) {
    await target.goto('/passwords');
    await target.waitForFunction(() => window.Vault?.unlocked());
    await target.evaluate(async () => { await window.Vault.ensureIdentityKeys(); });

    await source.goto('/passwords');
    const label = 'Shared fixture ' + randomBytes(10).toString('hex');
    secrets.push(label);
    const created = source.waitForResponse(response => response.url().endsWith('/vaults') && response.request().method() === 'POST');
    await source.locator('[\\@click="createSharedVault()"]:visible').first().click();
    const modal = source.locator('[role=dialog]:visible');
    await modal.locator('[x-model="$store.confirm.input"]').fill(label);
    await modal.locator('button').last().click();
    const { id } = await (await created).json();
    await source.waitForFunction(id => {
        const node = document.querySelector('[data-ll-feature="passwords"]');
        return window.Alpine.$data(node).sharedVaults.some(vault => vault.id === id);
    }, id);

    await source.evaluate(async id => {
        const node = document.querySelector('[data-ll-feature="passwords"]');
        const passwords = window.Alpine.$data(node);
        passwords.openShareDialog(id);
        passwords.shareDialog.identifier = 'transfer-destination@example.test';
        passwords.shareDialog.role = 'manage';
        await passwords.lookUpRecipient();
        if (!passwords.shareDialog.resolved) throw new Error('Test recipient lookup failed');
        await passwords.confirmShare();
    }, id);
    await target.reload();
    await target.waitForFunction(id => {
        const node = document.querySelector('[data-ll-feature="passwords"]');
        return window.Alpine?.$data(node)?.pendingInvites?.some(entry => entry.vault_id === id);
    }, id);
    await target.evaluate(async id => {
        const node = document.querySelector('[data-ll-feature="passwords"]');
        const passwords = window.Alpine.$data(node);
        await passwords.acceptInvite(passwords.pendingInvites.find(entry => entry.vault_id === id));
    }, id);

    await assertStrictProfile(await source.goto('/profile/export'));
    const send = source.locator('[data-ll-feature="sharedOwnership"] form[data-member]');
    await send.locator('[data-ownership-password]').fill(password);
    await send.locator('button[type=submit]').click();
    await source.waitForFunction(() => {
        const panel = document.querySelector('[data-ll-feature="sharedOwnership"]');
        return panel.querySelector('[role=status]').textContent === panel.dataset.offered;
    });

    await assertStrictProfile(await target.goto('/profile/export'));
    const receive = target.locator('[data-ll-feature="sharedOwnership"] form[data-offer]');
    await receive.locator('[data-ownership-password]').fill(password);
    await receive.locator('button[type=submit]').click();
    await target.waitForFunction(() => {
        const panel = document.querySelector('[data-ll-feature="sharedOwnership"]');
        return panel.querySelector('[role=status]').textContent === panel.dataset.accepted;
    });

    const memberships = page => page.evaluate(async () => (await fetch('/vaults')).json());
    assert((await memberships(target)).some(entry => entry.vault_id === id && entry.owner));
    assert(!(await memberships(source)).some(entry => entry.vault_id === id));
    await target.goto('/passwords');
    await target.waitForFunction(label => {
        const node = document.querySelector('[data-ll-feature="passwords"]');
        return window.Alpine?.$data(node)?.sharedVaults?.some(entry => entry.name === label);
    }, label);
}

export async function checkAccountTransfer({ browser, baseURL, password, secrets, guardContext }) {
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

    const sourceArchive = await openArchive(source, sourcePhrase);
    const exportForm = sourceArchive.locator('form').first();
    await exportForm.locator('[data-transfer-passphrase]').fill(archivePhrase);
    await exportForm.locator('[data-transfer-confirm]').fill(archivePhrase);
    const download = source.waitForEvent('download');
    await exportForm.locator('button[type=submit]:not([data-transfer-stream])').click();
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
        inert.on('request', request => {
            if (request.isNavigationRequest() || new URL(request.url()).pathname.startsWith('/account/transfer')) submissions++;
        });
        const inertExport = panel.locator('form').first();
        await inertExport.locator('[data-transfer-passphrase]').fill(archivePhrase);
        await inertExport.locator('[data-transfer-confirm]').fill(archivePhrase);
        await inertExport.locator('button[type=submit]:not([data-transfer-stream])').click();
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
    const targetArchive = await openArchive(target, destinationPhrase);
    const restoreForm = targetArchive.locator('form').last();
    await restoreForm.locator('[data-transfer-archive]').setInputFiles(archivePath);
    await restoreForm.locator('[data-transfer-passphrase]').fill(archivePhrase);
    await restoreForm.locator('[data-transfer-password]').fill(password);
    await restoreForm.locator('button[type=submit]').click();
    await target.waitForFunction(selector => document.querySelector(selector).querySelector('[role=status]').textContent.trim(), archivePanel);
    assert.equal(await targetArchive.locator('[role=status]').textContent(),
        await targetArchive.getAttribute('data-imported'), 'The destination rejected the archive: ' + errors.join(', '));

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
    await checkSharedOwnership(source, target, password, secrets);
    await checkPublicLinkHandoff(browser, baseURL, source, target, password, secrets, guardContext, original.imageBytes);
    assert.deepEqual(errors, []);
    await source.context().close();
    await target.context().close();
}
