export default () => ({
    open: false,
    mode: 'unlock',
    rememberDevice: false,
    pass: '', pass2: '', pass3: '', accountPassword: '', code: '', recovery: '', error: '', busy: false,
    init() {
        // No vault yet: prompt setup automatically, once per tab session.
        if (this.$root.dataset.configured === 'false' && ! sessionStorage.getItem('vault.setup-prompted')) {
            sessionStorage.setItem('vault.setup-prompted', '1');
            this.mode = 'setup';
            this.open = true;
        }
    },
    selectMode(mode) {
        this.mode = mode;
        this.error = '';
    },
    close(saved = false) {
        if (!this.open || this.busy || (!saved && this.mode === 'recovery')) return;
        window.Vault.cancelRecovery();
        this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = this.recovery = '';
        this.open = false;
    },
    panel() {
        this.mode = this.$store.vault.configured ? 'unlock' : 'setup';
        this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = this.recovery = this.error = '';
        this.open = true;
    },
    async doSetup() {
        if (this.busy) return;
        this.error = '';
        if (this.pass.length < 10) { this.error = this.$root.dataset.errShort; return; }
        if (this.pass !== this.pass2) { this.error = this.$root.dataset.errMismatch; return; }
        this.busy = true;
        try { this.recovery = await this.$store.vault.setup(this.pass, this.rememberDevice); this.mode = 'recovery'; }
        catch (e) { this.error = this.$root.dataset.errGeneric; }
        finally { this.busy = false; this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = ''; }
    },
    async doUnlock() {
        if (this.busy) return;
        this.error = ''; this.busy = true;
        try { await this.$store.vault.unlock(this.pass, this.rememberDevice); this.open = false; }
        catch (e) { this.error = this.$root.dataset.errWrong; }
        // Don't leave the passphrase resident in component memory after use.
        finally { this.busy = false; this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = ''; }
    },
    async doRecover() {
        if (this.busy) return;
        this.error = ''; this.busy = true;
        // Recovery unlocks the in-memory key; then FORCE a new passphrase (the
        // forgotten one is unknown) — this also mints a fresh recovery code.
        try { await this.$store.vault.recover(this.code, this.rememberDevice); this.pass = this.pass2 = this.pass3 = ''; this.mode = 'setnew'; }
        catch (e) { this.error = this.$root.dataset.errRecover; }
        finally { this.busy = false; this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = ''; }
    },
    async doSetNew() {
        if (this.busy) return;
        this.error = '';
        if (this.pass.length < 10) { this.error = this.$root.dataset.errShort; return; }
        if (this.pass !== this.pass2) { this.error = this.$root.dataset.errMismatch; return; }
        this.busy = true;
        try { this.recovery = await this.$store.vault.setPassphrase(this.pass, this.accountPassword); this.mode = 'recovery'; }
        catch (e) {
            if (e?.accountPassword) this.error = this.$root.dataset.errAccountPassword;
            else this.error = e?.status === 429 ? this.$root.dataset.errBusy : this.$root.dataset.errChange;
        }
        finally { this.busy = false; this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = ''; }
    },
    recoverPanel() {
        this.mode = 'recover';
        this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = this.recovery = this.error = '';
        this.open = true;
    },
    changePanel() {
        this.mode = 'change';
        this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = this.recovery = this.error = '';
        this.open = true;
    },
    async doChange() {
        if (this.busy) return;
        this.error = '';
        if (this.pass2.length < 10) { this.error = this.$root.dataset.errShort; return; }
        // Confirm the NEW passphrase — without this a typo in the new pass is
        // wrapped unnoticed, so only the recovery code can open the vault after.
        if (this.pass2 !== this.pass3) { this.error = this.$root.dataset.errMismatch; return; }
        this.busy = true;
        // A passphrase change also mints a fresh recovery code, shown once.
        try { this.recovery = await this.$store.vault.changePassphrase(this.pass, this.pass2, this.accountPassword); this.mode = 'recovery'; }
        catch (e) {
            if (e?.accountPassword) this.error = this.$root.dataset.errAccountPassword;
            else this.error = e?.status === 429 ? this.$root.dataset.errBusy : this.$root.dataset.errChange;
        }
        finally { this.busy = false; this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = ''; }
    },
});
