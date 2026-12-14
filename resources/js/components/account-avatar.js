export default () => ({
    get src() { return this.$store.privateAvatar.src; },
    get has() { return !!this.src; },
    busy: false,
    error: '',
    maxBytes: 10 * 1024 * 1024,
    async pick(e) {
        const file = e.target.files && e.target.files[0];
        e.target.value = '';
        if (!file) return;
        this.error = '';
        if (!/^image\//.test(file.type)) { this.error = this.$root.dataset.avatarNotImage; return; }
        if (file.size > this.maxBytes) { this.error = this.$root.dataset.avatarTooBig; return; }
        const bytes = await window.llCrop(file);
        if (!bytes) return; // cancelled
        this.busy = true;
        try {
            await this.$store.privateAvatar.save(bytes);
            window.llToast?.(this.$root.dataset.avatarSaved);
        } catch { this.error = this.$root.dataset.avatarFailed; }
        finally { this.busy = false; }
    },
    async remove() {
        if (!await this.$store.confirm.ask(this.$root.dataset.avatarRemoveConfirm)) return;
        this.busy = true;
        try {
            await this.$store.privateAvatar.save(null);
        } catch { this.error = this.$root.dataset.avatarFailed; }
        finally { this.busy = false; }
    },
});
