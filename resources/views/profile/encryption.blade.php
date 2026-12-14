<x-layouts.app :title="__('account.nav_encryption')">
    <div class="mx-auto w-full max-w-[1700px]">
        @include('profile._header', ['title' => __('account.nav_encryption'), 'subtitle' => __('vault.settings_hint')])

        <div class="mt-5 ll-card">
            <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ __('vault.settings_heading') }}</h2>
            <div class="mt-4 flex flex-wrap gap-3">
                <template x-if="$store.vault.configured">
                    <div class="flex flex-wrap gap-3">
                        <x-button variant="secondary" type="button" x-on:click="$dispatch('vault-change')">{{ __('vault.change_action') }}</x-button>
                        <x-button variant="secondary" type="button" x-on:click="$dispatch('vault-recover')">{{ __('vault.reset_action') }}</x-button>
                    </div>
                </template>
                <template x-if="! $store.vault.configured">
                    <x-button variant="secondary" type="button" x-on:click="$dispatch('vault-panel')">{{ __('vault.setup') }}</x-button>
                </template>
            </div>
            <div class="mt-4 text-sm text-gray-600 dark:text-gray-400">
                <p>{{ __('account.device_key_warning') }}</p>
                <a class="mt-2 inline-block text-accent underline" href="{{ route('profile.sessions') }}#lost-device">{{ __('account.device_lost') }}</a>
            </div>
        </div>
    </div>
    @include('vault._panel', ['serverConfigured' => \App\Models\Vault::current() !== null])
</x-layouts.app>
