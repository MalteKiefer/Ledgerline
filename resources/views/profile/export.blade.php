<x-layouts.app :title="__('account.export_heading')">
    <div class="mx-auto w-full max-w-[1700px]">
        @include('profile._header', ['title' => __('account.export_heading'), 'subtitle' => __('account.export_hint')])

        <div class="mt-5 ll-card flex flex-col items-start gap-4 sm:flex-row sm:items-center">
            <span class="ll-chip h-11 w-11 shrink-0" style="--chip: #3fae9f"><x-icon name="arrow-down-tray" class="h-6 w-6" /></span>
            <p class="flex-1 text-sm text-gray-500 dark:text-gray-400">{{ __('account.export_hint') }}</p>
            <x-button :href="route('account.export')" icon="arrow-down-tray" class="shrink-0">{{ __('account.export_button') }}</x-button>
        </div>
        <section class="mt-5 ll-card">
            <h2 class="text-lg font-semibold">{{ __('account.transfer_heading') }}</h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('account.transfer_device') }}</p>
            <x-button variant="secondary" :href="route('profile.encryption')" class="mt-3">{{ __('account.transfer_encryption') }}</x-button>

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
