<x-layouts.app :title="__('settings.contacts_section')">
    <x-page-heading :title="__('settings.contacts_section')" :subtitle="__('settings.contacts_desc')" />

    <form method="POST" action="{{ route('settings.contacts.update') }}" class="mt-6 space-y-6">
        @csrf
        @method('PUT')

        <div class="ll-card space-y-3">
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('settings.contacts_alert_hint') }}</p>
            <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                <input type="checkbox" name="birthday[]" value="desktop" @checked(in_array('desktop', $birthday, true)) class="rounded border-gray-300 dark:border-gray-600">
                {{ __('settings.contacts_birthday') }}
            </label>
            <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                <input type="checkbox" name="anniversary[]" value="desktop" @checked(in_array('desktop', $anniversary, true)) class="rounded border-gray-300 dark:border-gray-600">
                {{ __('settings.contacts_anniversary') }}
            </label>
        </div>

        <p class="text-xs text-gray-400 dark:text-gray-500">{{ __('settings.contacts_zk_note') }}</p>

        <div class="flex justify-end">
            <x-button variant="primary" type="submit">{{ __('common.save') }}</x-button>
        </div>
    </form>
</x-layouts.app>
