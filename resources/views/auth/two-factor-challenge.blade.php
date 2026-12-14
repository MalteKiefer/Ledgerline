<x-layouts.guest :title="__('auth_ui.twofa_title')">
    <div class="ll-card">
        <h1 class="text-center text-xl font-semibold text-gray-900 dark:text-gray-100">{{ __('auth_ui.twofa_title') }}</h1>
        <p class="mt-2 text-center text-sm text-gray-600 dark:text-gray-400">{{ __('auth_ui.twofa_intro') }}</p>

        @if ($errors->any())
            <x-alert variant="error" class="mt-4" role="alert">{{ $errors->first() }}</x-alert>
        @endif

        <form method="POST" action="{{ route('two-factor.login.store') }}" class="mt-6 space-y-4">
            @csrf
            <div>
                <label for="code" class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('auth_ui.twofa_code') }}</label>
                <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" autofocus required
                    class="w-full rounded-lg border border-gray-300 dark:border-gray-700 bg-white dark:bg-[#1c1c1e] px-3 py-2 text-sm tracking-widest text-gray-900 dark:text-gray-100 focus:border-accent focus:ring-accent">
            </div>
            <x-button variant="primary" size="lg" type="submit" class="w-full">
                {{ __('auth_ui.twofa_verify') }}
            </x-button>
        </form>

        <details class="mt-4" @if ($errors->any()) open @endif>
            <summary class="cursor-pointer text-center text-xs text-accent hover:underline">{{ __('auth_ui.twofa_use_recovery') }}</summary>
            <form method="POST" action="{{ route('two-factor.login.store') }}" class="mt-4 space-y-4">
                @csrf
                <div>
                    <label for="recovery_code" class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">{{ __('auth_ui.twofa_recovery') }}</label>
                    <input id="recovery_code" name="recovery_code" type="text" autocomplete="one-time-code" required
                        class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 focus:border-accent focus:ring-accent dark:border-gray-700 dark:bg-[#1c1c1e] dark:text-gray-100">
                </div>
                <x-button variant="primary" size="lg" type="submit" class="w-full">{{ __('auth_ui.twofa_verify') }}</x-button>
            </form>
        </details>
    </div>
</x-layouts.guest>
