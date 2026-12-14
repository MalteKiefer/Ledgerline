export default () => ({
    src: null,
    get has() { return !!this.src; },
    async sync(unlocked) {
        const store = window.LLModuleStore.profile;
        this.src = null;
        if (!unlocked) { store.reset(); return; }
        try {
            const data = store.loaded ? store.data : await store.load();
            if (!window.Vault.unlocked()) { store.reset(); return; }
            if (/^data:image\/jpeg;base64,[a-zA-Z0-9+/]+=*$/.test(data.avatar)) this.src = data.avatar;
        } catch { store.reset(); }
    },
    async save(bytes) {
        const store = window.LLModuleStore.profile;
        const avatar = bytes ? await new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = reject;
            reader.readAsDataURL(new Blob([bytes], { type: 'image/jpeg' }));
        }) : null;
        if (!window.Vault.unlocked() || !store.loaded) throw new Error('Profile unavailable');
        store.data.avatar = avatar;
        if (!await store.flush()) {
            if (store.data) store.data.avatar = this.src;
            throw new Error('Profile save failed');
        }
        if (window.Vault.unlocked()) this.src = avatar;
    },
});
