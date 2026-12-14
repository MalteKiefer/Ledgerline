import { bootStore } from '../shared/zk-module';

// Never load a remote image supplied by a stored invoice profile or partner.
export function localLogo(value) {
    return typeof value === 'string' && /^data:image\/(?:png|jpeg|webp|gif);base64,[A-Za-z0-9+/]+=*$/.test(value) ? value : '';
}

export function companyProfile(data = {}) {
    const profile = {
        name: '', address: '', email: '', phone: '', tax_id: '', vat_id: '', website: '',
        iban: '', bic: '', bank_name: '', contacts: [], logo: '',
        currency: 'EUR', number_format: 'YYYY-NNNN', next_number: 1, default_vat_rate: 19,
        payment_terms_days: 14, vat_ist: true, footer_text: '', payment_methods: '', payment_terms_text: '',
        accent: '#111827', heading: '#6b7280', template: 'editorial', font: '',
        mail_subject: '', mail_body: '', mail_signature: '',
        ...JSON.parse(JSON.stringify(data)),
    };
    profile.logo = localLogo(profile.logo);
    if (! /^#[0-9a-f]{6}$/i.test(profile.accent)) profile.accent = '#111827';
    if (! /^#[0-9a-f]{6}$/i.test(profile.heading)) profile.heading = '#6b7280';
    if (! /^[a-z0-9 ',_-]*$/i.test(profile.font)) profile.font = '';
    return profile;
}

export default () => ({
    tab: 'info', state: 'boot', busy: false, status: '', locked: true,
    profile: companyProfile(),
    async init() {
        this.$watch(() => this.$store.vault.unlocked, () => this.load());
        await this.load();
    },
    async load() {
        this.status = '';
        this.state = 'boot';
        this.profile = companyProfile();
        this.locked = true;
        try {
            if (! await bootStore(this.$store, 'company') || ! this.$store.vault.unlocked) {
                window.LLModuleStore.company.reset();
                window.LLInvoicesStore.reset();
                this.state = 'locked';
                return;
            }
            this.profile = companyProfile(window.LLModuleStore.company.data.profile);
            this.state = 'ready';
            const invoices = window.LLInvoicesStore;
            if (! invoices.loaded) await invoices.load();
            const year = String(new Date().getFullYear());
            this.locked = invoices.degraded || invoices.data.invoices.some((i) => ! i.trashed && String(i.issueDate || '').slice(0, 4) === year);
        } catch {
            if (this.state !== 'ready') this.state = 'error';
        }
    },
    async chooseLogo(input) {
        const file = input.files[0];
        if (! file) return;
        input.value = '';
        this.busy = true;
        this.status = '';
        try {
            if (file.size > 2 * 1024 * 1024 || ! /^image\/(png|jpeg|gif|webp)$/.test(file.type)) throw new Error();
            const image = await createImageBitmap(file);
            image.close();
            const url = await new Promise((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(reader.result);
                reader.onerror = reject;
                reader.readAsDataURL(file);
            });
            if (! localLogo(url)) throw new Error();
            if (this.$store.vault.unlocked) this.profile.logo = url;
        } catch {
            this.status = 'logo';
        } finally { this.busy = false; }
    },
    async save() {
        const store = window.LLModuleStore.company;
        if (this.busy || ! this.$store.vault.unlocked || ! store.loaded) return;
        this.busy = true;
        this.status = '';
        try {
            const profile = companyProfile(this.profile);
            profile.contacts = profile.contacts.filter((row) => Object.values(row).some((v) => String(v).trim()));
            store.data.profile = profile;
            if (! await store.flush()) throw new Error();
            if (this.$store.vault.unlocked) {
                this.profile = companyProfile(store.data.profile);
                this.status = 'saved';
            }
        } catch { this.status = 'error'; }
        finally { this.busy = false; }
    },
});
