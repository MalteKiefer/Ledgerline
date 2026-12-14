@props(['dialog' => 'shareDialog', 'lookup' => 'lookUpRecipient()'])

<div class="space-y-3">
    <div class="flex items-end gap-2">
        <label class="min-w-0 flex-1 text-xs font-medium text-gray-600 dark:text-gray-300">
            {{ __('files.folder_recipient') }}
            <input type="text" x-model="{{ $dialog }}.identifier" autocomplete="off"
                @input="{{ $dialog }}.resolved = null; {{ $dialog }}.fingerprintStatus = null; {{ $dialog }}.notice = ''"
                @keydown.enter.prevent="{{ $lookup }}" :disabled="{{ $dialog }}.lookingUp || {{ $dialog }}.sharing"
                class="mt-1 block min-h-11 w-full rounded-xl border-gray-300 text-sm focus:border-accent focus:ring-accent dark:border-gray-700 dark:bg-gray-800">
        </label>
        <x-button variant="primary" @click="{{ $lookup }}"
            ::disabled="{{ $dialog }}.lookingUp || {{ $dialog }}.sharing || !{{ $dialog }}.identifier.trim()">
            <span x-show="!{{ $dialog }}.lookingUp">{{ __('files.folder_look_up') }}</span>
            <span x-show="{{ $dialog }}.lookingUp">…</span>
        </x-button>
    </div>
    <template x-if="{{ $dialog }}.resolved && ['new','verified'].includes({{ $dialog }}.fingerprintStatus)">
        <div class="space-y-3">
            <div class="rounded-xl border border-gray-200 p-3 text-xs dark:border-gray-800" role="status">
                <p class="font-medium">{{ __('files.folder_fingerprint_label') }}</p>
                <p class="mt-1 break-all font-mono" x-text="{{ $dialog }}.resolved?.fingerprint"></p>
                <p x-show="{{ $dialog }}.fingerprintStatus === 'new'" class="mt-1 text-amber-700 dark:text-amber-300">{{ __('files.folder_fingerprint_new') }}</p>
                <p x-show="{{ $dialog }}.fingerprintStatus === 'verified'" class="mt-1 flex items-center gap-1 text-green-700 dark:text-green-400">
                    <x-icon name="check-circle" class="h-4 w-4" /> {{ __('files.folder_fingerprint_verified') }}
                </p>
            </div>
            <label class="block text-xs font-medium text-gray-600 dark:text-gray-300">
                {{ __('files.folder_role_label') }}
                <select x-model="{{ $dialog }}.role" :disabled="{{ $dialog }}.sharing"
                    class="mt-1 block w-full rounded-xl border-gray-300 text-sm focus:border-accent focus:ring-accent dark:border-gray-700 dark:bg-gray-800">
                    @foreach (['read', 'edit', 'manage'] as $role)
                        <option value="{{ $role }}">{{ __('files.folder_role_'.$role) }}</option>
                    @endforeach
                </select>
            </label>
            {{ $slot }}
        </div>
    </template>
    <x-alert variant="warning" role="alert" x-show="{{ $dialog }}.notice" x-cloak x-text="{{ $dialog }}.notice" />
</div>
