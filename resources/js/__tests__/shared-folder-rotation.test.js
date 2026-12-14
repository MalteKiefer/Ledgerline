import { afterEach, expect, it, vi } from 'vitest';
import files from '../components/files';
import { Vault, VaultShareCrypto } from '../vault';

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

it('preserves access to current and historical folder files after key rotation', async () => {
    const vaultId = 'folder';
    const currentBytes = new Uint8Array([9, 8, 7]);
    const priorBytes = new Uint8Array([3, 2, 1]);
    const folderKey = Uint8Array.from(atob(await VaultShareCrypto.newVaultKey()), char => char.charCodeAt(0));
    const meta = { name: 'document.txt', mime: 'text/plain' };
    const current = Vault.encryptContentWith(currentBytes, meta, folderKey);
    const prior = Vault.encryptContentWith(priorBytes, meta, folderKey);

    vi.stubGlobal('window', { llToast: vi.fn() });
    vi.stubGlobal('document', { querySelector: () => null });
    vi.spyOn(VaultShareCrypto, 'verifyMembers').mockResolvedValue();
    vi.spyOn(VaultShareCrypto, 'wrapVaultKeyFor').mockResolvedValue('new-wrap');

    let requestBody;
    vi.stubGlobal('fetch', vi.fn(async (_url, options) => {
        requestBody = JSON.parse(options.body);
        return new Response(JSON.stringify({version: 8}), {status: 200});
    }));

    const page = Object.assign(files(), {
        $store: { confirm: { ask: async () => true }, vault: { unlocked: true } },
        managingFolderVaultId: vaultId,
        managingFolderVaultMembers: [
            { id: 1, user_id: 1, status: 'active' },
            { id: 2, user_id: 2, status: 'active' },
            { id: 3, user_id: 3, status: 'pending' },
        ],
        _folderKeys: { [vaultId]: folderKey },
        _folderVersion: { [vaultId]: 7 },
        sharedTree: { [vaultId]: { folders: [], files: [{
            blob: 'current',
            encFileKey: current.encFileKey,
            versions: [{ blob: 'prior', encFileKey: prior.encFileKey }],
        }] } },
        sharedFolders: [{ vaultId, name: 'Folder' }],
    });

    await page.removeFolderMember(2);

    expect(requestBody.expected_version).toBe(7);
    expect(requestBody.members.map(member => member.user_id)).toEqual([1, 3]);
    const replacementKey = page._folderKeys[vaultId];
    expect(replacementKey).not.toEqual(folderKey);
    const { files: manifestFiles } = await VaultShareCrypto.openVaultManifest(requestBody.sealed_manifest, replacementKey);
    const updated = manifestFiles[0];
    expect(updated.blob).toBe('current');
    expect(updated.versions[0].blob).toBe('prior');
    expect(Vault.decryptFileWith(await current.blob.arrayBuffer(), updated.encFileKey, replacementKey)).toEqual(currentBytes);
    expect(Vault.decryptFileWith(await prior.blob.arrayBuffer(), updated.versions[0].encFileKey, replacementKey)).toEqual(priorBytes);
    expect(page.sharedTree[vaultId].files[0].encFileKey).toBe(updated.encFileKey);
});
