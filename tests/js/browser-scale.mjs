import assert from 'node:assert/strict';

// Synthetic metadata only. Never persist fixtures or fetch photo contents.
// Assert bounded DOM growth rather than comparing wall times across CI hosts.
export async function checkScale(page, visit, check) {
    await visit('/files');
    await page.locator('[data-files-browser]').waitFor();
    const start = Date.now();
    await page.evaluate(() => {
        const files = window.Alpine.$data(document.querySelector('[x-data^="vaultFiles"]'));
        files.manifest.files = Array.from({ length: 50000 }, (_, i) => ({
            id: String(i), name: 'document-' + i + '.txt', size: 1024, folder: null, mime: 'text/plain',
        }));
        files.layout = 'list';
    });
    const rows = page.locator('[data-files-browser] tbody tr');
    await page.waitForFunction(() => document.querySelectorAll('[data-files-browser] tbody tr').length === 50);
    const pager = page.locator('[data-file-pages]');
    await pager.locator('[aria-label=next]').click();
    await rows.getByText('document-50.txt', { exact: true }).waitFor();
    const search = page.locator('input[x-model=query]').first();
    await search.fill('document-49999.txt');
    await rows.getByText('document-49999.txt', { exact: true }).waitFor();
    assert.equal(await rows.count(), 1);
    check();
    console.log('50000 file records, second page and search (ms):', Date.now() - start);

    await visit('/gallery');
    await page.waitForFunction(() => {
        const data = window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]'));
        return data.state === 'ready' && !data._pipelineRunning && !data.progress.active;
    });
    const ready = Date.now();
    await page.evaluate(() => {
        const gallery = window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]'));
        gallery.view = 'library';
        gallery.index.photos = Array.from({ length: 100000 }, (_, i) => ({
            id: String(i), name: 'photo-' + i + '.jpg', failed: true, _tries: 2,
            created: new Date(Date.UTC(2026, 0, 1) - i * 60000).toISOString(),
        }));
        gallery._mut++;
    });
    const grid = page.locator('[data-photo-window]');
    await grid.locator('[data-photo-tile="0"]').waitFor({ state: 'attached' });
    const tiles = grid.locator('[data-photo-tile]');
    assert(await tiles.count() < 300);
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    await grid.locator('[data-photo-tile="99999"]').waitFor({ state: 'attached' });
    assert(await tiles.count() < 300);
    assert.equal(await grid.locator('[data-photo-tile="0"]').count(), 0);
    check();
    console.log('100000 photo records, scroll to last (ms), live tiles:', Date.now() - ready, await tiles.count());
}
