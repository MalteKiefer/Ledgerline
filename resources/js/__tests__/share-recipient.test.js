import { afterEach, describe, expect, it, vi } from 'vitest';
import { resolveRecipient } from '../shared/share-recipient';

vi.mock('../shared/api', () => ({ jsonHeaders: () => ({}) }));
vi.mock('../vault', () => ({ VaultShareCrypto: { fingerprint: async () => 'computed' } }));

const labels = { fingerprintChangedWarn: 'changed', recipientNotFound: 'missing', saveFailed: 'failed' };
const recipient = { user_id: 7, fingerprint: 'computed' };

function setup(stored, response = recipient) {
    const sharing = { loaded: true, data: { knownFingerprints: { 7: stored } } };
    vi.stubGlobal('window', { LLModuleStore: { sharing } });
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, json: async () => response })));
    const dialog = { vaultId: 1, identifier: 'person@example.test', resolved: { user_id: 99 } };
    return { dialog, sharing };
}

afterEach(() => vi.unstubAllGlobals());

describe('shared recipient lookup', () => {
    it.each([[undefined, 'new'], ['computed', 'verified']])('reports %s as %s without pinning a key', async (stored, status) => {
        const { dialog, sharing } = setup(stored);
        await resolveRecipient(dialog, labels);
        expect(dialog.resolved).toEqual(recipient);
        expect(dialog.fingerprintStatus).toBe(status);
        expect(sharing.data.knownFingerprints[7]).toBe(stored);
    });

    it.each([['previous', 'computed'], [undefined, 'incorrect']])('blocks mismatched fingerprints', async (stored, fingerprint) => {
        const { dialog } = setup(stored, { ...recipient, fingerprint });
        await resolveRecipient(dialog, labels);
        expect(dialog.resolved).toBeNull();
        expect(dialog.notice).toBe('changed');
    });

    it('does not expose a recipient while loading or after a failed comparison', async () => {
        const { dialog, sharing } = setup();
        sharing.loaded = false;
        sharing.load = vi.fn(async () => { throw new Error('unavailable'); });
        await resolveRecipient(dialog, labels);
        expect(sharing.load).toHaveBeenCalledOnce();
        expect(dialog.resolved).toBeNull();
        expect(dialog.notice).toBe('failed');
        expect(dialog.lookingUp).toBe(false);
    });

    it('ignores a stale response and prevents parallel requests', async () => {
        const { dialog } = setup();
        const first = resolveRecipient(dialog, labels);
        dialog.identifier = 'other@example.test';
        await resolveRecipient(dialog, labels);
        await first;
        expect(fetch).toHaveBeenCalledOnce();
        expect(dialog.resolved).toBeNull();
    });
});
