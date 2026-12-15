import assert from 'node:assert/strict';
import { request } from 'playwright-core';

export async function assertStrictProfile(response) {
    const policy = await response.headerValue('content-security-policy');
    assert.match(policy, /(?:^|; )script-src 'self' 'wasm-unsafe-eval' 'sha256-/);
    assert(!policy.includes("'unsafe-eval'"));
}

function assertNoViolations(page) {
    return page.evaluate(() => window.appCspViolations)
        .then(violations => assert.deepEqual(violations, []));
}

export async function checkSecuritySettings({ page, visit, png, password, currentOtp }) {
    const dialog = page.locator('[role="dialog"]:visible');
    console.log('Checking strict account profile');
    await assertStrictProfile(await visit('/profile/account'));
    const avatar = page.locator('[x-data="accountAvatar"]');
    await avatar.locator('input[type="file"]').setInputFiles({
        name: 'avatar.png',
        mimeType: 'image/png',
        buffer: Buffer.from(png, 'base64'),
    });
    await dialog.locator('[\\@click="confirm()"]').click();
    await avatar.locator('img[src^="data:image/jpeg;base64,"]').waitFor();
    await avatar.locator('[\\@click="remove()"]').click();
    await dialog.locator('[\\@click="$store.confirm.yes()"]').click();
    await avatar.locator('img').waitFor({ state: 'hidden' });
    await assertNoViolations(page);

    console.log('Checking strict device profile');
    const devices = async () => assertStrictProfile(await visit('/profile/devices'));
    await devices();
    await page.locator(`[x-on\\:click="start('app')"]`).click();
    await page.locator('img[src^="data:image/svg+xml"]').waitFor();
    await assertNoViolations(page);
    await devices();
    await page.locator(`[x-on\\:click="start('cli')"]`).click();
    const code = await page.locator('code[x-text="code"]').innerText();
    assert(code);
    const api = await request.newContext({ baseURL: new URL(page.url()).origin });
    try {
        const deviceName = 'Browser verification device';
        const claim = await api.post('/api/v1/auth/pair', { data: { code, device_name: deviceName } });
        assert.equal(claim.status(), 200);
        await page.locator('[x-text="deviceName"]').filter({ hasText: deviceName }).waitFor();
        await page.locator('[x-on\\:click="approve()"]').click();
        await page.locator('[x-show="status===\'approved\' || status===\'consumed\'"]').waitFor();
        const collect = await api.post('/api/v1/auth/pair/collect', { data: { code } });
        assert(collect.ok());
        const { token } = await collect.json();
        assert.equal(typeof token, 'string');
        await page.locator('[x-text="d.name"]').filter({ hasText: deviceName }).waitFor();
        const wipe = page.locator('[x-on\\:click="wipeDevice(d.id)"]:visible');
        await wipe.click();
        await wipe.waitFor({ state: 'hidden' });
        await page.locator('[x-on\\:click="revokeDevice(d.id)"]:visible').click();
        await page.locator('[x-text="d.name"]').waitFor({ state: 'hidden' });
        assert.equal((await api.get('/api/v1/me', { headers: { Accept: 'application/json', Authorization: 'Bearer ' + token } })).status(), 401);
    } finally {
        await api.dispose();
    }
    await assertNoViolations(page);

    console.log('Checking strict two-factor profile');
    const security = await page.goto('/profile/security');
    if (new URL(security.url()).pathname === '/user/confirm-password') {
        await page.locator('input[name="password"]').fill(password);
        const submitted = page.waitForResponse(response => response.request().method() === 'POST'
            && new URL(response.url()).pathname === '/user/confirm-password');
        await page.locator('form[action$="/user/confirm-password"] button[type="submit"]').click();
        const confirmation = await submitted;
        const status = await page.request.get('/user/confirmed-password-status', { headers: { Accept: 'application/json' } });
        assert.equal((await status.json()).confirmed, true,
            `Password confirmation returned ${confirmation.status()} and left the browser at ${new URL(page.url()).pathname}`);
        // Fortify navigates after the POST. Keep the next explicit navigation
        // from interrupting the destination document while its assets load.
        await page.waitForURL(url => url.pathname !== '/user/confirm-password', { waitUntil: 'load' });
        await page.waitForFunction(() => window.Alpine?.store('vault')?.ready);
    }
    await assertStrictProfile(await visit('/profile/security'));
    const toggle = page.locator('form[action$="/user/two-factor-authentication"] button[type="submit"]');
    await toggle.click();
    await page.locator('#code').fill(currentOtp());
    await page.locator('form[action$="/user/confirmed-two-factor-authentication"] button[type="submit"]').click();
    await page.locator('#code').waitFor({ state: 'hidden' });
    await page.locator('form[action$="/user/two-factor-recovery-codes"] button[type="submit"]').waitFor();
    await toggle.click();
    await page.locator('form[action$="/user/two-factor-recovery-codes"]').waitFor({ state: 'hidden' });
    await assertNoViolations(page);
}
