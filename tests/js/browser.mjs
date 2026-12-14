// End-to-end test of the production asset bundle. Never connects to a deployed site.
import { checkProcessing } from './browser-processing.mjs';
import { checkPublicShares } from './browser-public-shares.mjs';
import { checkAccountTransfer } from './browser-account-transfer.mjs';
import { assertStrictProfile, checkSecuritySettings } from './browser-security-settings.mjs';
import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { mkdtempSync, mkdirSync, rmSync, readFileSync, existsSync, writeFileSync, readdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { createServer } from 'node:net';
import { once } from 'node:events';
import { checkScale } from './browser-scale.mjs';
import { chromium, firefox, webkit } from 'playwright-core';

assert(existsSync('public/build/manifest.json') && !existsSync('public/hot'), 'Build assets and stop Vite before testing');
// Budget all initial guest scripts including Vite's shared chunks, uncompressed.
const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'));
const guestScripts = new Set(['resources/js/guest.js']);
let guestBytes = 0;
for (const key of guestScripts) {
    const chunk = manifest[key];
    guestBytes += readFileSync(join('public/build', chunk.file)).length;
    for (const dep of chunk.imports ?? []) guestScripts.add(dep);
}
assert(guestBytes <= 80 * 1024, 'Guest bundle exceeds 80 KiB');
const temp = mkdtempSync(join(tmpdir(), 'ledgerline-browser-'));
const storage = join(temp, 'storage');
const database = join(temp, 'test.sqlite');
const listener = createServer().listen(0, '127.0.0.1');
await once(listener, 'listening');
const address = '127.0.0.1:' + listener.address().port;
listener.close();
const baseURL = 'http://' + address;
const password = randomBytes(24).toString('hex');
const phrase = randomBytes(24).toString('hex');
const note = 'canary-' + randomBytes(20).toString('hex');
const env = {
    PATH: process.env.PATH, HOME: temp, APP_URL: baseURL, APP_ENV: 'production', APP_DEBUG: 'false',
    APP_KEY: 'base64:' + randomBytes(32).toString('base64'), APP_CONFIG_CACHE: temp + '/config.php',
    APP_ROUTES_CACHE: temp + '/routes.php', LARAVEL_STORAGE_PATH: storage, DB_CONNECTION: 'sqlite',
    DB_DATABASE: database, DB_URL: '', QUEUE_CONNECTION: 'sync', CACHE_STORE: 'file', FILES_DISK: 'local',
    SESSION_DRIVER: 'file', SESSION_ENCRYPT: 'true', SESSION_SECURE_COOKIE: 'false', MAIL_MAILER: 'array',
    LOG_CHANNEL: 'single', BROWSER_TEST_PASSWORD: password,
};
const endpoint = process.env.LEDGERLINE_TEST_S3_ENDPOINT;
if (endpoint) {
    assert.match(endpoint, /^http:\/\/127\.0\.0\.1:\d+$/);
    Object.assign(env, {
        FILES_DISK: 'files', FILES_S3_ENDPOINT: endpoint, FILES_S3_BUCKET: 'll-browser',
        FILES_S3_KEY: 'testing', FILES_S3_SECRET: 'testing', FILES_S3_REGION: 'us-east-1', FILES_S3_USE_PATH_STYLE: 'true',
    });
}
let server, browser;
try {
    for (const dir of ['app/private', 'logs', 'framework/cache/data', 'framework/sessions', 'framework/views']) {
        mkdirSync(join(storage, dir), { recursive: true });
    }
    writeFileSync(database, '');
    const php = args => execFileSync('php', ['-d', 'variables_order=EGPCS', ...args], {env, encoding: 'utf8'});
    php(['artisan', 'migrate', '--force']);
    const links = JSON.parse(php(['-r', String.raw`
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        foreach (['browser', 'transfer-source', 'transfer-destination'] as $name) {
            App\Models\User::factory()->admin()->create(['email'=>$name.'@example.test','password'=>getenv('BROWSER_TEST_PASSWORD')]);
        }
        $user = App\Models\User::factory()->create();
        $reset = Illuminate\Support\Facades\Password::createToken($user);
        $token = App\Models\InviteLink::newToken();
        $link = new App\Models\InviteLink;
        $link->forceFill(['user_id'=>App\Models\User::factory()->create()->id,
             'token_hash'=>App\Models\InviteLink::hashToken($token),'expires_at'=>now()->addDay()])->save();
        echo json_encode([
            (new Illuminate\Auth\Notifications\ResetPassword($reset))->toMail($user)->actionUrl,
            route('invite.show',$link).'#token='.$token,
        ]);
    `]));
    server = spawn('php', ['-d', 'variables_order=EGPCS', '-d', 'upload_max_filesize=80M', '-d', 'post_max_size=82M',
        '-S', address, resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],
        {cwd: 'public', env, stdio: 'ignore'});
    const engine = process.env.LEDGERLINE_BROWSER || 'chrome';
    assert(['chrome', 'firefox', 'webkit'].includes(engine));
    browser = engine === 'chrome' ? await chromium.launch({ channel: 'chrome', headless: true })
        : await (engine === 'firefox' ? firefox : webkit).launch({ headless: true });
    const context = await browser.newContext({baseURL, serviceWorkers: 'block'});
    const page = await context.newPage();
    page.setDefaultTimeout(60000);
    await page.addInitScript(() => {
        window.appCspViolations = [];
        document.addEventListener('securitypolicyviolation', event => {
            window.appCspViolations.push([event.effectiveDirective, event.blockedURI]);
        });
    });
    if (engine === 'chrome') await page.addInitScript(() => {
        window.previewJobs = 0;
        window.Worker = class extends Worker {
            constructor(url, options) {
                super(url, options);
                if (String(url).includes('gallery-render.worker')) this.addEventListener('message', ({ data }) => {
                    if (data?.thumb?.length && data.medium?.length && data.phash && data.exif) window.previewJobs++;
                });
            }
        };
    });
    const errors = [];
    const secrets = [note, phrase];
    const tokens = links.map(url => new URLSearchParams(new URL(url).hash.slice(1)).get('token'));
    const auditRequest = req => {
        if (tokens.some(token => req.url().includes(token))) errors.push('token in URL');
        if (secrets.some(secret => req.url().includes(secret) || req.postDataBuffer()?.includes(secret))) errors.push('cleartext request');
    };
    const guardContext = async browserContext => {
        // Observe local uploads without replaying their multipart bodies through
        // WebKit's interception. Only cross-origin requests need interception.
        browserContext.on('request', auditRequest);
        await browserContext.route(url => url.origin !== baseURL, route => {
            errors.push('external request');
            return route.abort();
        });
    };
    await guardContext(context);
    page.on('pageerror', e => errors.push('browser error: ' + e.name + ' ' + e.message.slice(0,95)));
    page.on('response', response => {
        const path = new URL(response.url()).pathname;
        if (response.status() === 409 && path === '/gallery/blobs/reconcile' && response.request().method() === 'POST') return;
        if (response.status() >= 400) errors.push(response.status() + ' ' + path);
    });
    const check = () => assert.deepEqual(errors, []);
    const visit = async path => {
        const res = await page.goto(path, {waitUntil:'load'});
        await assertStrictProfile(res);
        assert(res.ok() && new URL(res.url()).pathname === path, 'Unexpected response for ' + path);
        await page.waitForFunction(() => window.Alpine?.store('vault')?.ready);
        check();
        return res;
    };
    // Invite acceptance signs in another user. Keep its cookies and storage isolated.
    const authContext = await browser.newContext({baseURL, serviceWorkers: 'block'});
    await guardContext(authContext);
    const auth = await authContext.newPage();
    auth.setDefaultTimeout(12000);
    for (const [i, url] of links.entries()) {
        await auth.goto(url);
        await auth.fill('form[data-secret-link] #password', password + 'Aa1!');
        assert(!new URL(auth.url()).hash);
        await auth.fill('#password_confirmation', password + 'Aa1!');
        await auth.click('form[data-secret-link] button[type=submit]');
        await auth.waitForURL(i ? '**/dashboard' : '**/login');
        check();
    }
    await authContext.close();
    const login = await page.goto('/login');
    assert(login.ok() && new URL(login.url()).pathname === '/login', 'Expected the signed-out login page');
    assert.equal(await page.evaluate(() => typeof window.Vault), 'undefined', 'Guest loads no vault or module stores');
    await page.fill('#email', 'browser@example.test');
    await page.fill('#password', password);
    await page.click('button[type=submit]');
    await page.waitForURL('**/dashboard');
    check();
    const modal = page.locator('[role=dialog]:visible');
    await modal.locator('[x-model=pass]').fill(phrase);
    await modal.locator('[x-model=pass2]').fill(phrase);
    await modal.locator('button').last().click();
    const recovery = await modal.locator('pre').innerText();
    assert.equal(recovery.replace(/\s/g, '').length, 64);
    secrets.push(recovery);
    await modal.locator('button').last().click();
    await modal.waitFor({ state: 'hidden' });
    const vaultButton = page.locator('button[data-unlocked-title]');
    assert.equal(await vaultButton.getAttribute('aria-label'), await vaultButton.getAttribute('data-unlocked-title'));
    assert.equal(await vaultButton.getAttribute('title'), await vaultButton.getAttribute('data-unlocked-title'));
    const bellLabel = await page.evaluate(() => {
        const bell = document.querySelector('[x-data="notificationBell"]');
        return [window.Alpine.$data(bell).fmt(new Date().toISOString()), bell.dataset.now];
    });
    assert.equal(bellLabel[0], bellLabel[1]);
    await page.evaluate(() => {
        window.testPrompt = window.Alpine.store('confirm').prompt("Confirm the user's value", { ok: 'Run check' });
    });
    await modal.getByText("Confirm the user's value", { exact: true }).waitFor();
    await modal.locator('[x-model="$store.confirm.input"]').fill('accepted');
    await modal.getByRole('button', { name: 'Run check' }).click();
    assert.equal(await page.evaluate(() => window.testPrompt), 'accepted');
    check();
    if (process.env.LEDGERLINE_SCALE === '1') await checkScale(page, visit, check);
    await visit('/notes');
    await page.waitForFunction(() => window.LLNotesStore.loaded);
    await page.locator('[\\@click="newNote()"]:visible').first().click();
    await page.locator('textarea[x-model="current.content"]:visible').fill(note);
    const prompt = page.waitForEvent('dialog');
    const failedImport = page.evaluate(() => window.dispatchEvent(new Event('vite:preloadError')));
    const dialog = await prompt;
    assert.equal(dialog.type(), 'confirm');
    await dialog.dismiss();
    await failedImport;
    assert.equal(await page.locator('textarea[x-model="current.content"]:visible').inputValue(), note);
    const savedNote = await page.evaluate(() => window.LLNotesStore.flush());
    check();
    assert(savedNote);
    if (engine === 'chrome') {
        // Keep the tab unlocked during a network interruption. The journal must
        // contain only sealed data and must be replayed after reconnect.
        await context.setOffline(true);
        await page.waitForFunction(() => !navigator.onLine);
        const offlineText = 'offline-' + note;
        await page.locator('textarea[x-model="current.content"]:visible').fill(offlineText);
        await page.waitForFunction(() => window.LLNotesStore.offline);
        assert(await page.evaluate(async marker => {
            await window.LLNotesStore._chain;
            const db = await new Promise((ok, fail) => {
                const open = indexedDB.open('ll-sealed-sync');
                open.onsuccess = () => ok(open.result);
                open.onerror = () => fail(open.error);
            });
            try {
                const records = await new Promise((ok, fail) => {
                    const get = db.transaction('stores').objectStore('stores').getAll();
                    get.onsuccess = () => ok(get.result);
                    get.onerror = () => fail(get.error);
                });
                return records.some(r => Object.keys(r.pending).length) && !JSON.stringify(records).includes(marker);
            } finally { db.close(); }
        }, note));
        const replay = page.waitForResponse(r => r.url().endsWith('/notes/store') && r.request().method() === 'PUT');
        await context.setOffline(false);
        assert((await replay).ok());
        await visit('/notes');
        await page.waitForFunction(text => window.LLNotesStore.data?.notes.some(item => item.content === text), offlineText);
        await page.locator('[\\@click="open(n)"]:visible').first().click();
        await page.locator('textarea[x-model="current.content"]:visible').fill(note);
        assert(await page.evaluate(() => window.LLNotesStore.flush()));
        check();
    }
    await visit('/files');
    await page.locator('[data-files-browser]').waitFor();
    const file = Buffer.alloc(9 * 1024 * 1024, note);
    const stored = page.waitForResponse(r => r.url().endsWith('/files/store') && r.request().method() === 'PUT');
    await page.locator('input[type=file][multiple]').first().setInputFiles({ name:note + '.txt', mimeType:'text/plain', buffer:file });
    assert((await stored).ok());
    await visit('/files');
    await page.waitForFunction(text => window.LLFilesStore.data?.files.some(item => item.name === text + '.txt'), note);
    const menuButton = page.locator('[x-ref="amTrigger"]:visible').first();
    await menuButton.click();
    const menu = page.locator('[x-ref="amPanel"]:visible').first();
    await menu.waitFor();
    await page.waitForFunction(() => Array.from(document.querySelectorAll('[x-ref="amPanel"]'))
        .some(panel => panel.getClientRects().length && panel.style.top !== ''));
    const box = await menu.boundingBox();
    const viewport = page.viewportSize();
    assert(box && viewport && box.x > 0 && box.y > 0
        && box.x + box.width <= viewport.width && box.y + box.height <= viewport.height,
    'Menu sits outside the viewport: ' + JSON.stringify({ box, viewport, style: await menu.getAttribute('style') }));
    await page.keyboard.press('Escape');
    await menu.waitFor({ state: 'hidden' });
    check();
    await visit('/gallery');
    await page.waitForFunction(() => window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]')).state === 'ready');
    const png = await page.evaluate(() => {
        const canvas = document.createElement('canvas');
        canvas.getContext('2d').fillRect(0,0,120,120);
        return canvas.toDataURL().split(',')[1];
    });
    const photoSaved = page.waitForResponse(r => r.url().endsWith('/gallery/store') && r.request().method() === 'PUT');
    await page.locator('input[type=file][multiple]').first().setInputFiles({
        name:note + '.png', mimeType:'image/png', buffer:Buffer.concat([Buffer.from(png,'base64'),file]),
    });
    assert((await photoSaved).ok());
    await page.locator('[data-photo-tile]').getByRole('button', { name: note + '.png' }).first().waitFor();
    // The first PUT saves the original. Do not navigate away mid preview upload.
    await page.waitForFunction(() => {
        const gallery = window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]'));
        return !gallery.uploading && !gallery._pipelineRunning && !gallery.progress.active
            && gallery.index.photos.some(p => p.thumbRef);
    });
    if (engine === 'chrome') assert(await page.evaluate(() => window.previewJobs > 0), 'No worker preview');
    assert(await page.evaluate(() => window.LLGalleryStore.flush()));
    await visit('/gallery');
    await page.waitForFunction(text => window.LLGalleryStore.data?.photos.some(item => item.name === text + '.png' && item.originalRef), note);
    // Simulate an existing Live Photo uploaded by a browser without HEIC support.
    // The sample is a synthetic 160x128 red to blue gradient encoded by ImageMagick.
    const heic = Buffer.from('AAAAGGZ0eXBoZWl4AAAAAG1pZjFoZWl4AAABQG1ldGEAAAAAAAAAIWhkbHIAAAAAAAAAAHBpY3QAAAAAAAAAAAAAAAAAAAAAImlsb2MAAAAAREAAAQABAAAAAAFgAAEAAAAAAAAAYwAAACNpaW5mAAAAAAABAAAAFWluZmUCAAAAAAEAAGh2YzEAAAAADnBpdG0AAAAAAAEAAADAaXBycAAAAKJpcGNvAAAAdmh2Y0MBBAgAAACZuAAAAAAe8AD8/fz8AAAPA2AAAQAXQAEMAf//BAgAAAMAmbgAAAMAAB66AkBhAAEAKkIBAQQIAAADAJm4AAADAAAeoBQgIEUpbqSSmubgIaDAgAAADIAAAAMAhGIAAQAHRAHBcrBiQAAAABRpc3BlAAAAAAAAAKAAAACAAAAAEHBpeGkAAAAAAwwMDAAAABZpcG1hAAAAAAAAAAEAAQOBAgMAAABrbWRhdAAAAF8oAa8TRsLlSQ3QBgv0JgpFbvoaKqHqUAuRj9qZyfz+e3zmFddsntj3hIHCclI8/JAAQCj7BYmgqSu1LT6HsjbbeMjpgqApV4/UDUbgSseSbN6J05P87NNW0vVvKbKvCw==', 'base64');
    const galleryInput = page.locator('input[type=file][multiple]').first();
    await page.evaluate(() => {
        window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]'))._decodeBitmap = async () => null;
    });
    await galleryInput.setInputFiles([
        { name: note + '.HEIC', mimeType: 'application/octet-stream', buffer: heic },
        { name: note + '.MOV', mimeType: 'video/quicktime', buffer: Buffer.from('motion clip') },
    ]);
    await page.waitForFunction(() => window.LLGalleryStore.data.photos.some(p => p.motionRef && p.failed && p._tries >= 2));
    await page.evaluate(() => window.LLGalleryStore.flush());
    await visit('/gallery');
    await page.waitForFunction(() => window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]')).state === 'ready');
    assert(await page.evaluate(async () => {
        const gallery = window.Alpine.$data(document.querySelector('[x-data^="vaultGallery"]'));
        const { originalRef, motionRef } = gallery.index.photos.find(p => p.motionRef);
        await gallery.retryFailed();
        const p = gallery.index.photos.find(item => item.originalRef === originalRef);
        return p.motionRef === motionRef && !p.failed && p.thumbRef && p.mediumRef && p.width === 160 && p.height === 128;
    }), 'Restore HEIC previews while retaining both encrypted Live Photo originals');
    await checkPublicShares({ browser, page, visit, baseURL, png, guardContext, note, errors });
    check();
    const tiles = /^https:\/\/tile\.openstreetmap\.org\/\d+\/\d+\/\d+\.png$/;
    await page.route(tiles, route => {
        const req = route.request();
        if (!['/gallery', '/explore'].includes(new URL(page.url()).pathname) ||
            req.method() !== 'GET' || req.resourceType() !== 'image' || req.headers().referer !== baseURL + '/') {
            errors.push('Unexpected tile request');
        }
        return route.fulfill({ contentType: 'image/png', body: Buffer.from(png, 'base64') });
    });
    if (process.env.LEDGERLINE_TEST_PHOTO) {
        await checkProcessing(page, visit, process.env.LEDGERLINE_TEST_PHOTO, secrets);
        check();
    }
    for (const path of ['/dashboard','/files','/gallery','/passwords','/todos','/bookmarks','/contacts','/mail',
        '/finance','/health','/explore','/calendar','/profile/calendar','/profile/mail-keys','/profile/encryption','/settings/backup']) {
        console.log('Checking', path);
        await visit(path);
        assert(await page.evaluate(() => window.Vault.unlocked()), 'Unexpected lock on ' + path);
        await page.waitForLoadState('networkidle');
        assert.deepEqual(await page.evaluate(() => window.appCspViolations), []);
        check();
        if (path === '/files' || path === '/gallery') {
            const root = page.locator(path === '/files' ? '[x-data^="vaultFiles"]' : '[x-data^="vaultGallery"]');
            await root.evaluate((el) => {
                const data = window.Alpine.$data(el);
                data.uploads = [
                    { name: 'first.jpg', state: 'done', progress: 100 },
                    { name: 'second.jpg', state: 'uploading', progress: 42 },
                    { name: 'third.jpg', state: 'pending', progress: 0 },
                    { name: 'fourth.jpg', state: 'error', error: 'Test failure', progress: 0 },
                ];
                if ('extractProgress' in data) data.extractProgress = { done: 1, total: 3 };
                else data.progress = { active: true, done: 1, total: 3 };
            });
            const tray = page.locator('[data-upload-tray]');
            await tray.getByText('Test failure').waitFor();
            assert.deepEqual(await tray.locator('progress:visible').evaluateAll((bars) => bars.map(b => [b.value, b.max])),
                [[2, 4], [1, 3], [42, 100]]);
            await page.evaluate(() => window.llToast('Transfer status'));
            await page.getByText('Transfer status').waitFor();
            await page.waitForFunction(() => document.querySelector('[data-toasts]').getBoundingClientRect().bottom
                < document.querySelector('[data-upload-tray]').getBoundingClientRect().top);
            const toggle = tray.locator('button[aria-expanded]');
            await toggle.click();
            await tray.locator('progress').first().waitFor({ state: 'hidden' });
            assert.equal(await tray.locator('progress:visible').count(), 0);
            assert.match(await toggle.innerText(), /1 \/ 4/);
            assert.match(await toggle.getByRole('status').innerText(), /1/);
            await toggle.click();
            await root.evaluate((el) => {
                const data = window.Alpine.$data(el);
                data.uploads[1].state = 'done';
                if ('extractProgress' in data) data.extractProgress = null;
                else data.progress.active = false;
            });
            const close = tray.locator('button[aria-label]');
            assert.equal(await close.isVisible(), false);
            await root.evaluate(el => { window.Alpine.$data(el).uploads[2].state = 'done'; });
            await close.click();
            await tray.waitFor({ state: 'hidden' });
            check();
        }
        if (path === '/todos') {
            const desktop = page.viewportSize();
            await page.setViewportSize({ width: 390, height: 844 });
            const sidebar = page.locator('[\\@click="$store.nav.toggleSidebar()"]:visible').first();
            await sidebar.click();
            const sheet = page.locator('[role="dialog"][x-dialog="$store.nav.sidebarOpen"]');
            await sheet.waitFor();
            await page.waitForFunction(() => document.activeElement?.getAttribute('x-dialog') === '$store.nav.sidebarOpen');
            await page.keyboard.press('Escape');
            await sheet.waitFor({ state: 'hidden' });
            const add = page.locator('[\\@click="newTask()"]:visible').first();
            await add.focus();
            await add.press('Enter');
            const editor = page.locator('[role="dialog"][x-dialog="editorOpen"]');
            await editor.waitFor();
            await page.waitForFunction(() => document.querySelector('[x-dialog="editorOpen"]')?.contains(document.activeElement));
            const bounds = await editor.locator('.ll-dialog-wide').boundingBox();
            assert(bounds.width >= 340 && bounds.x + bounds.width <= 390);
            await page.keyboard.press('Escape');
            await editor.waitFor({ state: 'hidden' });
            assert(await add.evaluate(el => el === document.activeElement));
            await page.setViewportSize(desktop);
            check();
        }
        if (path === '/bookmarks') {
            const bookmarks = page.locator('[x-data^="bookmarks("]');
            await page.waitForFunction(() => window.Alpine.$data(document.querySelector('[x-data^="bookmarks("]')).state === 'ready');
            await bookmarks.evaluate(el => {
                window.Alpine.$data(el).bookmarks = [{ id: 'menu-test', title: 'Keyboard menu', url: 'https://example.test', tags: [] }];
            });
            const entry = bookmarks.getByText('Keyboard menu').locator('xpath=ancestor::li');
            const trigger = entry.locator('[x-ref="amTrigger"]');
            const panel = entry.locator('[x-ref="amPanel"]');
            await trigger.press('Enter');
            await panel.locator('button:focus').waitFor();
            await page.keyboard.press('Escape');
            await panel.waitFor({ state: 'hidden' });
            assert(await trigger.evaluate(el => el === document.activeElement));
        }
        if (path === '/mail') {
            const archive = page.locator('[x-data^="mailArchive("]');
            await archive.evaluate(el => {
                const data = window.Alpine.$data(el);
                data.cache = [{ id: 1, subject: 'Keyboard mail', folder: 'INBOX', ok: true, ts: Date.now() }];
                data.openMessage = row => { el.dataset.opened = row.id; };
            });
            await page.getByRole('button', { name: 'Keyboard mail' }).press('Enter');
            assert.equal(await archive.getAttribute('data-opened'), '1');
            assert.equal(await archive.evaluate(el => window.Alpine.$data(el).selected.length), 0);
        }
        if (path === '/passwords') {
            const passwords = page.locator('[x-data^="passwords("]');
            await passwords.evaluate(el => {
                window.Alpine.$data(el).current = { id: 'temporary', type: 'password', title: 'Keyboard', fields: { password: 'Temporary' } };
            });
            const reveal = passwords.locator('button[aria-label]:visible').filter({ has: page.locator('svg[x-show="!reveal[k]"]') });
            await reveal.press('Enter');
            assert.equal(await passwords.evaluate(el => window.Alpine.$data(el).reveal.password), true);
            await reveal.press('Space');
            assert.equal(await passwords.evaluate(el => window.Alpine.$data(el).reveal.password), false);
        }
        if (path === '/calendar') {
            const calendar = page.locator('[x-data^="calendar("]');
            await calendar.evaluate(el => { window.Alpine.$data(el).view = 'day'; });
            // Alpine keeps the hour grid mounted while the month view hides it.
            const hours = calendar.locator('button[data-hour]:visible');
            await hours.first().waitFor();
            await hours.first().press('ArrowDown');
            assert(await hours.nth(1).evaluate(el => el === document.activeElement), 'ArrowDown must focus the next hour');
            assert((await hours.nth(1).getAttribute('aria-label'))?.trim(), 'The focused hour needs a label');
            await page.keyboard.press('Enter');
            assert.equal(await calendar.evaluate(el => window.Alpine.$data(el).editorOpen), true);
            // The dialog takes focus on the next animation frame after Alpine renders.
            await page.locator('[x-dialog="editorOpen"]:focus-within').waitFor();
            await page.keyboard.press('Escape');
            await page.locator('[x-dialog="editorOpen"]').waitFor({ state: 'hidden' });
            await calendar.evaluate(el => window.Alpine.$data(el).openShareDialog(1));
            const input = page.locator('[x-model="shareDialog.identifier"]:visible');
            await input.fill('test@example.test');
            await calendar.evaluate(el => Object.assign(window.Alpine.$data(el).shareDialog, {
                resolved: { fingerprint: 'test-fingerprint' }, fingerprintStatus: 'new',
            }));
            await page.getByText('test-fingerprint').waitFor();
            await input.fill('new@example.test');
            await page.getByText('test-fingerprint').waitFor({ state: 'hidden' });
            await page.keyboard.press('Escape');
            await input.waitFor({ state: 'hidden' });
            check();
        }
        if (path === '/explore') {
            await page.locator('[x-ref="map"] img.leaflet-tile-loaded').first().waitFor();
        }
    }
    await visit('/notes');
    await page.waitForFunction(text => window.LLNotesStore.data?.notes.some(item => item.content === text), note);
    const search = page.locator('input[data-notes-search]:visible').first();
    await search.fill('missing-note-' + note);
    await page.getByText(/^(Keine Treffer|No matches)\.$/).first().waitFor();
    await search.fill('');
    check();
    // A real, independently authenticated browser with its own file session.
    const lostContext = await browser.newContext({baseURL, serviceWorkers: 'block'});
    await guardContext(lostContext);
    const lost = await lostContext.newPage();
    await lost.goto('/login');
    await lost.fill('#email', 'browser@example.test');
    await lost.fill('#password', password);
    await lost.click('button[type=submit]');
    await lost.waitForURL('**/dashboard');
    await lost.waitForFunction(() => window.Alpine?.store('vault')?.ready);
    await lost.evaluate(() => window.dispatchEvent(new CustomEvent('vault-panel')));
    const lostPass = lost.locator('[role=dialog]:visible [x-model=pass]');
    await lostPass.fill(phrase);
    await lostPass.press('Enter');
    await lost.waitForFunction(() => window.Vault.unlocked());
    const before = await lostContext.request.get('/vault', { headers: { Accept: 'application/json' } });
    assert.equal(before.status(), 200);
    await page.bringToFront();

    await assertStrictProfile(await visit('/profile/sessions'));
    await page.locator('#lost-device input[type=password]').fill(password);
    await page.locator('#lost-device button[type=submit]').click();
    await page.waitForURL('**/profile/encryption');
    const after = await lostContext.request.get('/vault', { headers: { Accept: 'application/json' }, maxRedirects: 0 });
    assert.equal(after.status(), 401);
    await lost.bringToFront();
    await lost.evaluate(() => window.dispatchEvent(new Event('online')));
    await lost.waitForURL('**/login');
    await lostContext.close();
    await page.bringToFront();
    await visit('/notes');
    // Revocation regenerates the session id. The tab key belongs to the old login.
    assert.equal(await page.evaluate(() => window.Vault.unlocked()), false);
    await page.evaluate(() => window.dispatchEvent(new CustomEvent('vault-panel')));
    await modal.locator('[x-model=pass]').fill(phrase);
    await modal.locator('[x-model=pass]').press('Enter');
    await page.waitForFunction(text => window.LLNotesStore.data?.notes.some(item => item.content === text), note);
    check();
    const second = await context.newPage();
    await second.goto(baseURL + '/notes');
    await second.waitForFunction(() => window.Alpine?.store('vault')?.ready);
    // The lock clears keys before the forced reload discards component state.
    await Promise.all([
        page.waitForEvent('load'),
        second.evaluate(() => { window.Vault.lock(); }),
    ]);
    await page.bringToFront();
    await page.waitForFunction(() => window.Alpine?.store('vault')?.ready && !window.Vault.unlocked());
    assert(!await page.evaluate(() => !!window.LLNotesStore.data));
    check();
    await second.close();
    await assertStrictProfile(await visit('/profile/encryption'));
    await page.evaluate(() => window.dispatchEvent(new CustomEvent('vault-recover')));
    await modal.locator('textarea[x-model=code]').fill(recovery);
    await modal.locator('button').last().click();
    const replacement = randomBytes(24).toString('hex');
    secrets.push(replacement);
    await modal.locator('[x-model=pass]').fill(replacement);
    await modal.locator('[x-model=pass2]').fill(replacement);
    await modal.locator('[x-model=accountPassword]').fill(password);
    await modal.locator('button').last().click();
    const rotated = await modal.locator('pre').innerText().catch(async error => {
        check();
        const message = await modal.locator('[x-text=error]:visible').allTextContents();
        throw new Error('Vault rotation failed ' + message.join(' '), { cause: error });
    });
    assert.notEqual(rotated, recovery);
    secrets.push(rotated);
    await modal.locator('button').last().click();
    assert.deepEqual(await page.evaluate(() => window.appCspViolations), []);
    await visit('/notes');
    await page.waitForFunction(text => window.LLNotesStore.data?.notes.some(item => item.content === text), note);
    check();
    if (engine === 'chrome') {
        await checkAccountTransfer({ browser, baseURL, password, secrets, guardContext });
        check();
    }
    await checkSecuritySettings({
        page, visit, png, password,
        currentOtp: () => php(['-r', String.raw`
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $user = App\Models\User::where('email', 'browser@example.test')->firstOrFail();
            echo app(PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp(decrypt((string) $user->two_factor_secret));
        `]),
    });
    check();
    for (const file of readdirSync(temp,{recursive:true,withFileTypes:true})) {
        if (!file.isFile()) continue;
        const contents = readFileSync(join(file.parentPath, file.name));
        assert(!secrets.some(value => contents.includes(value)), 'Cleartext found in server data');
    }
    console.log('Browser checks passed');
} finally {
    await browser?.close();
    server?.kill();
    rmSync(temp,{force:true,recursive:true});
}
