import { exportAccountArchive, importAccountArchive } from '../shared/account-transfer';
import { saveBlobAs } from '../shared/dom';

export default () => ({
    busy: false,
    status: '',
    completed: 0,
    total: 0,

    get locked() { return this.$store.vault.ready && !this.$store.vault.unlocked; },
    get unavailable() { return this.busy || !this.$store.vault.ready; },
    get hasProgress() { return this.busy && this.total > 0; },
    get canStreamArchive() { return typeof window.showSaveFilePicker === 'function'; },

    openVault() { this.$dispatch('vault-panel'); },

    guard(key) {
        if (!key || !window.Vault.unlocked() || window.Vault.vk !== key) {
            throw new Error('Vault session changed');
        }
    },

    async startTransfer(form, direction, streaming = false) {
        if (this.busy) return;
        this.status = '';
        this.completed = 0;
        this.total = 0;
        const key = window.Vault.vk;
        const root = this.$root;
        if (!window.Vault.unlocked()) {
            this.status = root.dataset.locked;
            return;
        }
        this.busy = true;
        const passphrase = form.querySelector('[data-transfer-passphrase]').value;
        const confirmation = form.querySelector('[data-transfer-confirm]')?.value;
        const accountPassword = form.querySelector('[data-transfer-password]')?.value;
        const file = form.querySelector('[data-transfer-archive]')?.files[0];
        form.reset();
        const guard = () => this.guard(key);
        const progress = (done, total) => {
            this.completed = done;
            this.total = total;
        };
        let writable;
        try {
            if (direction === 'export') {
                if (passphrase !== confirmation) {
                    this.status = root.dataset.mismatch;
                    return;
                }
                if (streaming) {
                    // The native picker requires the original submit gesture.
                    const handle = await window.showSaveFilePicker({ suggestedName: 'ledgerline-account.llaccount' });
                    guard();
                    writable = await handle.createWritable();
                }
                const archive = await exportAccountArchive(passphrase, guard, progress, window.Vault, writable);
                guard();
                if (writable) {
                    await writable.close();
                    writable = null;
                } else saveBlobAs(archive, 'ledgerline-account.llaccount', 'application/octet-stream');
                this.status = root.dataset.exported;
            } else {
                if (!(file instanceof File) || !file.size) throw new Error('Missing account archive');
                await importAccountArchive(file, passphrase, accountPassword, guard, progress);
                this.status = root.dataset.imported;
            }
        } catch (error) {
            if (streaming && error.name === 'AbortError') return;
            if (direction === 'import' && error.cause?.waitForStaging) {
                this.status = root.dataset.stagingPending;
                return;
            }
            if (direction === 'export' && Number.isSafeInteger(error.cause?.ownedSpaces)) {
                this.status = root.dataset.ownedSpaces.replace(':count', error.cause.ownedSpaces);
                return;
            }
            // Report the workflow state without displaying archive content or
            // server data that could include recipient metadata.
            this.status = direction === 'export' ? root.dataset.exportFailed : root.dataset.importFailed;
        } finally {
            if (writable) {
                try { await writable.abort(); } catch { /* The browser may already have closed the destination. */ }
            }
            this.busy = false;
        }
    },

    downloadArchive(event) {
        return this.startTransfer(event.currentTarget, 'export', event.submitter?.hasAttribute('data-transfer-stream'));
    },
    restoreArchive(event) { return this.startTransfer(event.currentTarget, 'import'); },
});
