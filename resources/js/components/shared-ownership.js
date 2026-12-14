import { apiRequest } from '../shared/api';
import { Vault, VaultShareCrypto } from '../vault';

const endpoint = '/account/shared-ownership';

async function verifyVault(vaultId) {
    if (!Vault.unlocked()) return false;
    const sessionKey = Vault.vk;
    const identity = await Vault.ensureIdentityKeys();
    const memberships = await apiRequest('GET', '/vaults');
    const member = memberships.find(entry => entry.vault_id === vaultId && entry.status === 'active');
    if (!member) return false;

    const encoded = await VaultShareCrypto.unwrapVaultKey(member.wrapped_vault_key, identity.sk, identity.mlkemSeed);
    const key = Uint8Array.from(atob(encoded), character => character.charCodeAt(0));
    try {
        const { sealed_manifest: manifest } = await apiRequest('GET', '/vaults/' + encodeURIComponent(vaultId) + '/store');
        if (manifest) await VaultShareCrypto.openVaultManifest(manifest, key);
        return Vault.unlocked() && Vault.vk === sessionKey;
    } finally {
        key.fill(0);
    }
}

export default () => ({
    eligible: [],
    offers: [],
    outgoing: [],
    status: '',
    busy: false,

    async init() {
        try {
            await this.reload();
        } catch {
            this.status = this.$root.dataset.failed;
        }
    },

    async reload() {
        const data = await apiRequest('GET', endpoint);
        this.eligible = data.eligible;
        this.offers = data.offers;
        this.outgoing = data.outgoing;
    },

    unlock() { this.$dispatch('vault-panel'); },

    offer(event) {
        const form = event.currentTarget;
        return this.submit(form, '/vault/' + encodeURIComponent(form.dataset.vault), {
            member: Number(form.dataset.member),
        }, this.$root.dataset.offered);
    },

    accept(event) {
        const form = event.currentTarget;
        return this.submit(form, '/offer/' + encodeURIComponent(form.dataset.offer), {}, this.$root.dataset.accepted);
    },

    cancel(event) {
        const form = event.currentTarget;
        return this.submit(form, '/offer/' + encodeURIComponent(form.dataset.offer), {}, this.$root.dataset.cancelled, 'DELETE');
    },

    async submit(form, path, body, success, method = 'POST') {
        if (this.busy) return;
        this.busy = true;
        const password = form.querySelector('[data-ownership-password]').value;
        form.reset();
        try {
            if (method !== 'DELETE' && !await verifyVault(form.dataset.vault)) {
                this.status = this.$root.dataset.unlock;
                return;
            }
            await apiRequest(method, endpoint + path, { ...body, current_password: password });
            await this.reload();
            this.status = success;
        } catch {
            this.status = this.$root.dataset.failed;
        } finally {
            this.busy = false;
        }
    },
});
