import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const popup = { id: 'me', url: 'chrome-extension://me/dist/src/popup.html' };
const page = origin => ({ id: 'me', tab: { id: 1 }, frameId: 0, url: origin + '/files' });
let dispatch, local, session;
function area(data) {
    return {
        get: async keys => Object.fromEntries([keys].flat().map(k => [k, data[k]])),
        set: async fields => Object.assign(data, fields),
        remove: async names => { for (const k of [names].flat()) delete data[k]; },
        setAccessLevel: vi.fn(),
    };
}

beforeEach(async () => {
    vi.resetModules();
    session = { vk: 'obsolete plaintext' };
    local = { serverUrl: 'https://cloud.example', token: 'legacy' };
    vi.stubGlobal('chrome', {
        storage: { local: area(local), session: area(session) },
        runtime: {
            id: 'me', getURL: path => 'chrome-extension://me' + path,
            onMessage: { addListener: fn => { dispatch = fn; } },
        },
        idle: { setDetectionInterval() {}, onStateChanged: { addListener() {} } },
        tabs: { query: async () => [] },
    });
    await import('../background.js');
});
afterEach(() => vi.unstubAllGlobals());

function send(type, sender) {
    return new Promise(resolve => {
        if (!dispatch({ type }, sender, resolve)) resolve(null);
    });
}

it('removes legacy session keys and expires wrapped sessions on worker restart', async () => {
    session.sessionBox = { expires: Date.now() - 1 };
    expect(await send('getState', popup)).toMatchObject({ unlocked: false });
    expect(session).toEqual({});
    expect(local.token).toBeUndefined();
    expect(local.tokenBox).toBeUndefined();
});

it('accepts web locks only from the paired server origin', async () => {
    session.sessionBox = { expires: Date.now() + 10000 };
    await send('webLock', page('https://unrelated.example'));
    expect(session.sessionBox).toBeDefined();
    await send('webLock', page('https://cloud.example'));
    expect(session.sessionBox).toBeUndefined();
});

it('denies privileged popup operations to content scripts', async () => {
    for (const type of ['pair', 'unpair', 'unlock', 'search', 'bookmarks.importBrowser', 'constructor']) {
        expect(await send(type, page('https://cloud.example'))).toBeNull();
    }
    expect(await send('match', page('http://insecure.example'))).toBeNull();
});
