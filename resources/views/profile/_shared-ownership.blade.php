<section class="mt-5 ll-card" x-data="sharedOwnership" data-ll-feature="sharedOwnership"
    data-failed="{{ __('account.ownership_failed') }}"
    data-unlock="{{ __('account.ownership_unlock') }}"
    data-offered="{{ __('account.ownership_offered') }}"
    data-cancelled="{{ __('account.ownership_cancelled') }}"
    data-accepted="{{ __('account.ownership_accepted') }}">
    <h2 class="text-lg font-semibold">{{ __('account.ownership_heading') }}</h2>
    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('account.ownership_description') }}</p>
    <x-button type="button" variant="secondary" x-on:click="unlock" class="mt-3">{{ __('vault.unlock') }}</x-button>

    <div x-cloak class="mt-4 grid gap-6 md:grid-cols-2">
        <div>
            <h3 class="font-semibold">{{ __('account.ownership_send') }}</h3>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300" x-show="!eligible.length">{{ __('account.ownership_empty_send') }}</p>
            <template x-for="item in eligible" :key="item.member">
                <form method="dialog" @submit.prevent="offer" :data-vault="item.vault" :data-member="item.member" class="mt-3 space-y-3">
                    <p class="text-sm"><span x-text="item.email"></span> · <span x-text="item.kind"></span></p>
                    <p class="break-all font-mono text-xs text-gray-600 dark:text-gray-300" x-text="item.vault"></p>
                    <label class="block text-sm">
                        {{ __('account.archive_account_password') }}
                        <input type="password" data-ownership-password autocomplete="current-password" maxlength="4096" required
                            class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700">
                    </label>
                    <x-button type="submit" variant="secondary" ::disabled="busy">{{ __('account.ownership_offer') }}</x-button>
                </form>
            </template>
            <template x-for="item in outgoing" :key="item.id">
                <form method="dialog" @submit.prevent="cancel" :data-offer="item.id" class="mt-4 space-y-3 border-t pt-3">
                    <p class="text-sm"><span x-text="item.email"></span> · <span x-text="item.kind"></span></p>
                    <label class="block text-sm">
                        {{ __('account.archive_account_password') }}
                        <input type="password" data-ownership-password autocomplete="current-password" maxlength="4096" required
                            class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700">
                    </label>
                    <x-button type="submit" variant="secondary" ::disabled="busy">{{ __('account.ownership_cancel') }}</x-button>
                </form>
            </template>
        </div>

        <div>
            <h3 class="font-semibold">{{ __('account.ownership_receive') }}</h3>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300" x-show="!offers.length">{{ __('account.ownership_empty_receive') }}</p>
            <template x-for="item in offers" :key="item.id">
                <form method="dialog" @submit.prevent="accept" :data-vault="item.vault_id" :data-offer="item.id" class="mt-3 space-y-3">
                    <p class="text-sm"><span x-text="item.email"></span> · <span x-text="item.kind"></span></p>
                    <p class="break-all font-mono text-xs text-gray-600 dark:text-gray-300" x-text="item.vault_id"></p>
                    <label class="block text-sm">
                        {{ __('account.archive_account_password') }}
                        <input type="password" data-ownership-password autocomplete="current-password" maxlength="4096" required
                            class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700">
                    </label>
                    <x-button type="submit" variant="primary" ::disabled="busy">{{ __('account.ownership_accept') }}</x-button>
                </form>
            </template>
        </div>
    </div>

    <p role="status" aria-live="polite" class="mt-3 text-sm" x-text="status"></p>
</section>
