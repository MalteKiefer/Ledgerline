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

    openVault() { this.$dispatch('vault-panel'); },

    guard(key) {
        if (!key || !window.Vault.unlocked() || window.Vault.vk !== key) {
            throw new Error('Vault session changed');
        }
    },

    async startTransfer(form, direction) {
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
        const data = new FormData(form);
        form.reset();
        const guard = () => this.guard(key);
        const progress = (done, total) => {
            this.completed = done;
            this.total = total;
        };
        try {
            if (direction === 'export') {
                if (data.get('passphrase') !== data.get('confirm')) {
                    this.status = root.dataset.mismatch;
                    return;
                }
                const archive = await exportAccountArchive(data.get('passphrase'), guard, progress);
                guard();
                saveBlobAs(archive, 'ledgerline-account.llaccount', 'application/octet-stream');
                this.status = root.dataset.exported;
            } else {
                const file = data.get('archive');
                if (!(file instanceof File) || !file.size) throw new Error('Missing account archive');
                await importAccountArchive(file, data.get('passphrase'), data.get('current_password'), guard, progress);
                this.status = root.dataset.imported;
            }
        } catch (error) {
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
            data.delete('passphrase');
            data.delete('confirm');
            data.delete('current_password');
            this.busy = false;
        }
    },

    downloadArchive(event) { return this.startTransfer(event.currentTarget, 'export'); },
    restoreArchive(event) { return this.startTransfer(event.currentTarget, 'import'); },
});
