import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';

// Optional production bundle test using the public NASA sample from
// scikit-image 0.24. Never substitute a personal photo in CI.
export async function checkProcessing(page, visit, imagePath, secrets) {
    const photo = readFileSync(imagePath);
    assert.equal(createHash('sha256').update(photo).digest('hex'),
        '88431cd9653ccd539741b555fb0a46b61558b301d4110412b5bc28b5e3ea6cb5');
    const phrase = 'astronaut wearing a space suit';
    const name = 'local-inference.png';
    const printed = 'LEDGERLINE DOCUMENT CHECK';
    secrets.push(name, phrase, printed);
    const upload = (buffer) => page.locator('input[type=file][multiple]').first().setInputFiles({
        name, mimeType:'image/png', buffer,
    });
    console.log('Checking local image search and face detection');
    await visit('/gallery');
    await page.waitForFunction(() => window.LLGalleryStore?.loaded);
    const saved = page.waitForResponse(r => r.url().endsWith('/gallery/store') && r.request().method() === 'PUT');
    await upload(photo);
    assert((await saved).ok());
    await page.waitForFunction(n => {
        const gallery = window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]'));
        return !gallery.uploading && !gallery._pipelineRunning && !gallery.progress.active
            && gallery.index.photos.some(p => p.name === n && p.thumbRef);
    }, name);
    assert(await page.evaluate(() => window.LLGalleryStore.flush()));
    await visit('/gallery');
    await page.waitForFunction(n => window.LLGalleryStore.data?.photos.some(p => p.name === n && p.thumbRef), name);
    const result = await page.evaluate(async query => {
        const gallery = window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]'));
        gallery.query = query;
        await gallery.searchClip();
        return gallery.searchResults?.[0]?.name;
    }, phrase);
    assert.equal(result, name);
    await page.evaluate(async () => {
        const gallery = window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]'));
        gallery.clearSearch();
        const p = gallery.index.photos.find(item => item.name === 'local-inference.png');
        Object.assign(p, {lat: '48.137430', lng: '11.575490'});
        await gallery.openViewer(p);
    });
    await page.locator('[x-text="viewerPlace"]').filter({hasText: /Munich|München/}).waitFor();
    await page.locator('[x-ref="minimap"] img.leaflet-tile-loaded').first().waitFor();
    await page.locator('[data-open-map]').click();
    await page.locator('[x-ref="locmap"] img.leaflet-tile-loaded').first().waitFor();
    await page.locator('[x-ref="locmap"] .leaflet-marker-icon').waitFor();
    assert.equal(await page.locator('[x-dialog="loc.open"] form:visible').count(), 0);
    assert.equal(await page.evaluate(() => window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]')).loc.readOnly), true);
    await page.keyboard.press('Escape');
    await page.locator('[data-scan-photo]').click();
    await page.waitForFunction(() => {
        const g = window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]'));
        return !g.peopleScanning && g.viewerScanned && g.viewerFaces().length > 0;
    });
    await page.waitForFunction(() => Array.from(document.querySelectorAll('aside[x-show="viewer.photo"] img[src^="blob:"]')).some(i => i.naturalWidth > 0));
    await page.evaluate(async () => {
        const gallery = window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]'));
        gallery.closeViewer();
        await gallery.scanFaces();
        await window.LLGalleryStore.flush();
    });
    await visit('/gallery');
    await page.waitForFunction(n => window.LLGalleryStore.data?.photos.some(p =>
        p.name === n && p.hasFaces > 0 && p.faceCropRefs?.length), name, {timeout: 30000});

    console.log('Checking sealed document text');
    await visit('/files');
    await page.waitForFunction(() => window.LLFilesStore.loaded);
    const png = await page.evaluate(text => {
        const canvas = document.createElement('canvas');
        canvas.width = 1200; canvas.height = 180;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = 'white'; ctx.fillRect(0,0,1200,180);
        ctx.fillStyle = 'black'; ctx.font = 'bold 56px Arial';
        ctx.fillText(text, 24, 115);
        return canvas.toDataURL().split(',')[1];
    }, printed);
    await upload(Buffer.from(png,'base64'));
    await page.waitForFunction(n => window.LLFilesStore.data?.files.some(f => f.name === n), name);
    await page.evaluate(async n => {
        const files = window.Alpine.$data(document.querySelector('[x-data^="vaultFiles"]'));
        const item = files.manifest.files.find(f => f.name === n);
        if (!item.textRef) await files.indexFile(item);
    }, name);
    await page.waitForFunction(n => window.LLFilesStore.data?.files.some(f => f.name === n && f.textRef), name, {timeout:45000});
    assert(await page.evaluate(() => window.LLFilesStore.flush()));
    await visit('/files');
    await page.waitForFunction(() => window.LLFilesStore.loaded);
    assert(await page.evaluate(async ({name,printed}) => {
        const f = window.LLFilesStore.data.files.find(f => f.name === name);
        const res = await fetch('/files/raw/' + f.textRef);
        return new TextDecoder().decode(window.Vault.decryptFile(await res.arrayBuffer(),f.textKey)).includes(printed);
    }, {name,printed}));
}
