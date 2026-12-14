import { jsonHeaders } from './api';
import { VaultShareCrypto } from '../vault';

export function recipientDialog(vaultId = null, open = false) {
    return {
        open, vaultId, identifier: '', role: 'read', lookingUp: false,
        resolved: null, fingerprintStatus: null, sharing: false, notice: '',
    };
}

// Publish the recipient only after both the server fingerprint and the
// locally stored fingerprint have been checked.
export async function resolveRecipient(dialog, labels) {
    const { vaultId } = dialog;
    const identifier = dialog.identifier.trim();
    if (!vaultId || !identifier || dialog.lookingUp || dialog.sharing) return;
    dialog.lookingUp = true;
    dialog.resolved = null;
    dialog.fingerprintStatus = null;
    dialog.notice = '';
    try {
        const response = await fetch('/vaults/' + vaultId + '/resolve-recipient', {
            method: 'POST', headers: jsonHeaders(), body: JSON.stringify({ identifier }),
        });
        if (!response.ok) {
            dialog.notice = response.status === 422 ? labels.recipientNotFound : labels.saveFailed;
            return;
        }
        const data = await response.json();
        const computed = await VaultShareCrypto.fingerprint(data.public_key, data.mlkem_public_key);
        if (!computed || computed !== data.fingerprint) {
            dialog.notice = labels.fingerprintChangedWarn;
            return;
        }
        const sharing = window.LLModuleStore.sharing;
        if (!sharing.loaded) await sharing.load();
        if (!sharing.loaded || dialog.vaultId !== vaultId || dialog.identifier.trim() !== identifier) return;
        const stored = sharing.data.knownFingerprints?.[data.user_id];
        if (stored && stored !== computed) {
            dialog.fingerprintStatus = 'changed';
            dialog.notice = labels.fingerprintChangedWarn;
            return;
        }
        dialog.fingerprintStatus = stored ? 'verified' : 'new';
        dialog.resolved = data;
    } catch {
        dialog.notice = labels.saveFailed;
    } finally {
        dialog.lookingUp = false;
    }
}
