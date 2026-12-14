<x-layouts.app :title="__('account.export_heading')">
    <div class="mx-auto w-full max-w-[1700px]">
        @include('profile._header', ['title' => __('account.export_heading'), 'subtitle' => __('account.export_hint')])

        <div class="mt-5 ll-card flex flex-col items-start gap-4 sm:flex-row sm:items-center">
            <span class="ll-chip h-11 w-11 shrink-0" style="--chip: #3fae9f"><x-icon name="arrow-down-tray" class="h-6 w-6" /></span>
            <p class="flex-1 text-sm text-gray-500 dark:text-gray-400">{{ __('account.export_hint') }}</p>
            <x-button :href="route('account.export')" icon="arrow-down-tray" class="shrink-0">{{ __('account.export_button') }}</x-button>
        </div>
        <section class="mt-5 ll-card" x-data="accountTransfer" data-ll-feature="accountTransfer"
            data-locked="{{ __('account.archive_unlock') }}"
            data-staging-pending="{{ __('account.archive_staging_pending') }}"
            data-owned-spaces="{{ __('account.archive_owned_spaces') }}"
            data-mismatch="{{ __('account.archive_mismatch') }}"
            data-exported="{{ __('account.archive_exported') }}"
            data-imported="{{ __('account.archive_imported') }}"
            data-export-failed="{{ __('account.archive_export_failed') }}"
            data-import-failed="{{ __('account.archive_import_failed') }}">
            <h2 class="text-lg font-semibold">{{ __('account.archive_heading') }}</h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('account.archive_description') }}</p>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('account.archive_limits') }}</p>
            <x-button type="button" variant="secondary" x-show="locked" x-on:click="openVault" class="mt-3">{{ __('vault.unlock') }}</x-button>

            <div class="mt-4 grid gap-6 md:grid-cols-2">
                {{-- Transfer controls stay out of native submissions if client code fails to start. --}}
                <form method="dialog" @submit.prevent="downloadArchive" class="space-y-4">
                    <h3 class="font-semibold">{{ __('account.archive_export') }}</h3>
                    <label class="block text-sm">
                        {{ __('account.archive_passphrase') }}
                        <input type="password" data-transfer-passphrase autocomplete="new-password" minlength="12" maxlength="4096" required
                            class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700">
                    </label>
                    <label class="block text-sm">
                        {{ __('account.archive_confirm_passphrase') }}
                        <input type="password" data-transfer-confirm autocomplete="new-password" minlength="12" maxlength="4096" required
                            class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700">
                    </label>
                    <x-button type="submit" variant="primary" ::disabled="unavailable">{{ __('account.archive_export') }}</x-button>
                    <x-button type="submit" variant="secondary" ::disabled="unavailable" x-show="canStreamArchive" x-cloak
                        data-transfer-stream>{{ __('account.archive_export_stream') }}</x-button>
                </form>

                <form method="dialog" @submit.prevent="restoreArchive" class="space-y-4">
                    <h3 class="font-semibold">{{ __('account.archive_import') }}</h3>
                    <label class="block text-sm">
                        {{ __('account.archive_file') }}
                        <input type="file" data-transfer-archive accept=".llaccount" required class="mt-1 block w-full text-sm">
                    </label>
                    <label class="block text-sm">
                        {{ __('account.archive_passphrase') }}
                        <input type="password" data-transfer-passphrase autocomplete="off" minlength="12" maxlength="4096" required
                            class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700">
                    </label>
                    <label class="block text-sm">
                        {{ __('account.archive_account_password') }}
                        <input type="password" data-transfer-password autocomplete="current-password" maxlength="4096" required
                            class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700">
                    </label>
                    <x-button type="submit" variant="primary" ::disabled="unavailable">{{ __('account.archive_import') }}</x-button>
                </form>
            </div>

            <progress x-show="hasProgress" x-cloak :value="completed" :max="total"
                aria-label="{{ __('account.archive_progress') }}" class="mt-4 w-full"></progress>
            <p role="status" aria-live="polite" class="mt-2 text-sm" x-text="status"></p>
        </section>

        @include('profile._shared-ownership')

        <section class="mt-5 ll-card">
            <h2 class="text-lg font-semibold">{{ __('account.transfer_heading') }}</h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('account.transfer_device') }}</p>
            <x-button variant="secondary" :href="route('profile.encryption')" class="mt-3">{{ __('account.transfer_encryption') }}</x-button>
            <x-button variant="secondary" :href="route('profile.public-link-transfers')" class="mt-3">{{ __('account.public_link_title') }}</x-button>

            <h3 class="mt-6 font-semibold">{{ __('account.transfer_destination_heading') }}</h3>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('account.transfer_destination') }}</p>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('account.transfer_limits') }}</p>
            <dl class="mt-4 divide-y divide-gray-200 dark:divide-gray-700">
                @foreach ([
                    ['files', 'files.index', 'files'],
                    ['gallery', 'gallery.index', 'gallery'],
                    ['passwords', 'passwords.index', 'passwords'],
                    ['contacts', 'contacts.index', 'contacts'],
                    ['calendar', 'calendar.index', 'calendar'],
                    ['bookmarks', 'bookmarks.index', 'bookmarks'],
                    ['mail', 'mail.index', 'mail'],
                    ['explore', 'explore', 'explore'],
                    ['health', 'health.index', 'health'],
                    ['finance', 'finance.index', 'finance'],
                ] as [$module, $route, $navKey])
                    @if (auth()->user()->canModule($module))
                        <div class="grid gap-1 py-3 sm:grid-cols-[9rem_1fr]">
                            <dt><a href="{{ route($route) }}" class="font-medium text-accent underline">{{ __('messages.nav.'.$navKey) }}</a></dt>
                            <dd class="text-sm text-gray-600 dark:text-gray-300">{{ __('account.transfer_'.$module) }}</dd>
                        </div>
                    @endif
                @endforeach
            </dl>
        </section>
    </div>
</x-layouts.app>
