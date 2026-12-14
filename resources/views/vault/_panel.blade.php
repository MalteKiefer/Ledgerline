@once
{{-- Zero-knowledge vault: setup / unlock / recover. All crypto happens in the
     browser via the $store.vault store; the server only holds ciphertext. --}}
<div x-data="{
        open: false,
        mode: 'unlock',
        rememberDevice: false,
        pass: '', pass2: '', pass3: '', accountPassword: '', code: '', recovery: '', error: '', busy: false,
        init() {
            // No vault yet: prompt setup automatically, once per tab session.
            @if (! ($serverConfigured ?? true))
                if (! sessionStorage.getItem('vault.setup-prompted')) {
                    sessionStorage.setItem('vault.setup-prompted', '1');
                    this.mode = 'setup';
                    this.open = true;
                }
            @endif
        },
        close(saved = false) {
            if (!this.open || this.busy || (!saved && this.mode === 'recovery')) return;
            window.Vault.cancelRecovery();
            this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = this.recovery = '';
            this.open = false;
        },
        panel() {
            this.mode = $store.vault.configured ? 'unlock' : 'setup';
            this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = this.recovery = this.error = '';
            this.open = true;
        },
        async doSetup() {
            if (this.busy) return;
            this.error = '';
            if (this.pass.length < 10) { this.error = '{{ __('vault.err_short') }}'; return; }
            if (this.pass !== this.pass2) { this.error = '{{ __('vault.err_mismatch') }}'; return; }
            this.busy = true;
            try { this.recovery = await $store.vault.setup(this.pass, this.rememberDevice); this.mode = 'recovery'; }
            catch (e) { this.error = '{{ __('vault.err_generic') }}'; }
            finally { this.busy = false; this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = ''; }
        },
        async doUnlock() {
            if (this.busy) return;
            this.error = ''; this.busy = true;
            try { await $store.vault.unlock(this.pass, this.rememberDevice); this.open = false; }
            catch (e) { this.error = '{{ __('vault.err_wrong') }}'; }
            // Don't leave the passphrase resident in component memory after use.
            finally { this.busy = false; this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = ''; }
        },
        async doRecover() {
            if (this.busy) return;
            this.error = ''; this.busy = true;
            // Recovery unlocks the in-memory key; then FORCE a new passphrase (the
            // forgotten one is unknown) — this also mints a fresh recovery code.
            try { await $store.vault.recover(this.code, this.rememberDevice); this.pass = this.pass2 = this.pass3 = ''; this.mode = 'setnew'; }
            catch (e) { this.error = '{{ __('vault.err_recover') }}'; }
            finally { this.busy = false; this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = ''; }
        },
        async doSetNew() {
            if (this.busy) return;
            this.error = '';
            if (this.pass.length < 10) { this.error = '{{ __('vault.err_short') }}'; return; }
            if (this.pass !== this.pass2) { this.error = '{{ __('vault.err_mismatch') }}'; return; }
            this.busy = true;
            try { this.recovery = await $store.vault.setPassphrase(this.pass, this.accountPassword); this.mode = 'recovery'; }
            catch (e) {
                if (e?.accountPassword) this.error = '{{ __('vault.err_account_password') }}';
                else this.error = e?.status === 429 ? '{{ __('vault.err_busy') }}' : '{{ __('vault.err_change') }}';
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
            if (this.pass2.length < 10) { this.error = '{{ __('vault.err_short') }}'; return; }
            // Confirm the NEW passphrase — without this a typo in the new pass is
            // wrapped unnoticed, so only the recovery code can open the vault after.
            if (this.pass2 !== this.pass3) { this.error = '{{ __('vault.err_mismatch') }}'; return; }
            this.busy = true;
            // A passphrase change also mints a fresh recovery code, shown once.
            try { this.recovery = await $store.vault.changePassphrase(this.pass, this.pass2, this.accountPassword); this.mode = 'recovery'; }
            catch (e) {
                if (e?.accountPassword) this.error = '{{ __('vault.err_account_password') }}';
                else this.error = e?.status === 429 ? '{{ __('vault.err_busy') }}' : '{{ __('vault.err_change') }}';
            }
            finally { this.busy = false; this.pass = this.pass2 = this.pass3 = this.accountPassword = this.code = ''; }
        },
     }" @vault-panel.window="panel()" @vault-change.window="changePanel()" @vault-recover.window="recoverPanel()">

    {{-- Monochrome padlock: open = unlocked, closed = locked / not set up. --}}
    {{-- No inline padlock here: the Files header renders the lock toggle next to
         Upload and opens this panel via the vault-panel window event. --}}

    <template x-teleport="body">
        <x-dialog x-id="['vault-title']" ::aria-labelledby="$id('vault-title')" show="open" close="close()">
            <div class="relative w-full max-w-md rounded-2xl border border-black/[0.06] bg-white p-6 shadow-xl">

                {{-- Set up --}}
                <template x-if="mode === 'setup'">
                    <div>
                        <h3 :id="$id('vault-title')" class="text-base font-semibold text-gray-900">{{ __('vault.setup_title') }}</h3>
                        <p class="mt-2 text-sm text-gray-600">{{ __('vault.setup_hint') }}</p>
                        <input type="password" x-model="pass" placeholder="{{ __('vault.passphrase') }}" class="mt-4 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <input type="password" x-model="pass2" placeholder="{{ __('vault.passphrase_confirm') }}" class="mt-2 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <p x-show="error" x-text="error" class="mt-2 text-sm text-red-600"></p>
                        <x-alert variant="warning" class="mt-3 text-xs">{{ __('vault.warning') }}</x-alert>
                        <div class="mt-5 flex justify-end gap-3">
                            <x-button variant="secondary" @click="close()">{{ __('common.cancel') }}</x-button>
                            <x-button variant="primary" @click="doSetup()" ::disabled="busy">{{ __('vault.create') }}</x-button>
                        </div>
                    </div>
                </template>

                {{-- Recovery code (shown once) --}}
                <template x-if="mode === 'recovery'">
                    <div>
                        <h3 :id="$id('vault-title')" class="text-base font-semibold text-gray-900">{{ __('vault.recovery_title') }}</h3>
                        <p class="mt-2 text-sm text-gray-600">{{ __('vault.recovery_hint') }}</p>
                        <pre class="mt-3 select-all whitespace-pre-wrap break-all rounded-md bg-gray-100 p-3 font-mono text-sm text-gray-900" x-text="recovery"></pre>
                        <div class="mt-5 flex justify-end">
                            <x-button variant="primary" @click="close(true)">{{ __('vault.saved_it') }}</x-button>
                        </div>
                    </div>
                </template>

                {{-- Unlock --}}
                <template x-if="mode === 'unlock'">
                    <div>
                        <h3 :id="$id('vault-title')" class="text-base font-semibold text-gray-900">{{ __('vault.unlock_title') }}</h3>
                        <p class="mt-2 text-sm text-gray-600">{{ __('vault.unlock_hint') }}</p>
                        <input type="password" x-model="pass" @keydown.enter="doUnlock()" placeholder="{{ __('vault.passphrase') }}" class="mt-4 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <p x-show="error" x-text="error" class="mt-2 text-sm text-red-600"></p>
                        <label class="mt-3 flex items-center gap-2 text-xs text-gray-600"><input type="checkbox" x-model="rememberDevice" class="rounded border-gray-300 text-gray-900 focus:ring-0">{{ __('vault.remember_device') }}</label>
                        <div class="mt-4 flex items-center justify-between">
                            <button type="button" @click="mode = 'recover'; error = ''" class="text-sm text-gray-500 hover:text-gray-900">{{ __('vault.forgot') }}</button>
                            <x-button variant="primary" @click="doUnlock()" ::disabled="busy">{{ __('vault.unlock') }}</x-button>
                        </div>
                    </div>
                </template>

                {{-- Change passphrase --}}
                <template x-if="mode === 'change'">
                    <div>
                        <h3 :id="$id('vault-title')" class="text-base font-semibold text-gray-900">{{ __('vault.change_title') }}</h3>
                        <p class="mt-2 text-sm text-gray-600">{{ __('vault.change_hint') }}</p>
                        <input type="password" x-model="pass" placeholder="{{ __('vault.change_current') }}" class="mt-4 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <input type="password" x-model="pass2" placeholder="{{ __('vault.change_new') }}" class="mt-2 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <input type="password" x-model="pass3" placeholder="{{ __('vault.passphrase_confirm') }}" class="mt-2 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <label class="mt-4 block text-sm font-medium text-gray-700">
                            {{ __('account.account_password') }}
                            <input type="password" x-model="accountPassword" autocomplete="current-password"
                                @keydown.enter="doChange()" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        </label>
                        <p x-show="error" x-text="error" class="mt-2 text-sm text-red-600"></p>
                        <div class="mt-5 flex justify-end gap-3">
                            <x-button variant="secondary" @click="close()">{{ __('common.cancel') }}</x-button>
                            <x-button variant="primary" @click="doChange()" ::disabled="busy || !accountPassword">{{ __('vault.change') }}</x-button>
                        </div>
                    </div>
                </template>

                {{-- Recover --}}
                <template x-if="mode === 'recover'">
                    <div>
                        <h3 :id="$id('vault-title')" class="text-base font-semibold text-gray-900">{{ __('vault.recover_title') }}</h3>
                        <p class="mt-2 text-sm text-gray-600">{{ __('vault.recover_hint') }}</p>
                        <textarea autocomplete="off" spellcheck="false" x-model="code" rows="2" class="mt-4 block w-full rounded-md border-gray-300 font-mono text-sm shadow-sm focus:border-accent focus:ring-accent"></textarea>
                        <p x-show="error" x-text="error" class="mt-2 text-sm text-red-600"></p>
                        <div class="mt-5 flex items-center justify-between">
                            <button type="button" @click="mode = 'unlock'; error = ''" class="text-sm text-gray-500 hover:text-gray-900">{{ __('common.cancel') }}</button>
                            <x-button variant="primary" @click="doRecover()" ::disabled="busy">{{ __('vault.restore') }}</x-button>
                        </div>
                    </div>
                </template>

                {{-- After a recovery unlock: set a NEW passphrase (the old one is unknown). --}}
                <template x-if="mode === 'setnew'">
                    <div>
                        <h3 :id="$id('vault-title')" class="text-base font-semibold text-gray-900">{{ __('vault.setnew_title') }}</h3>
                        <p class="mt-2 text-sm text-gray-600">{{ __('vault.setnew_hint') }}</p>
                        <input type="password" x-model="pass" placeholder="{{ __('vault.change_new') }}" class="mt-4 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <input type="password" x-model="pass2" placeholder="{{ __('vault.passphrase_confirm') }}" class="mt-2 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <label class="mt-4 block text-sm font-medium text-gray-700">
                            {{ __('account.account_password') }}
                            <input type="password" x-model="accountPassword" autocomplete="current-password"
                                @keydown.enter="doSetNew()" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        </label>
                        <p x-show="error" x-text="error" class="mt-2 text-sm text-red-600"></p>
                        <div class="mt-5 flex justify-end">
                            <x-button variant="primary" @click="doSetNew()" ::disabled="busy || !accountPassword">{{ __('vault.change') }}</x-button>
                        </div>
                    </div>
                </template>

            </div>
        </x-dialog>
    </template>
</div>
@endonce
