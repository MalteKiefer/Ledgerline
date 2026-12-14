@props([
    'compact' => false,
    'hint' => null,
    'retry' => 'window.location.reload()',
])

<template x-if="state === 'locked'">
    <div @class(['text-center', 'py-4' => $compact, 'mx-auto mt-16 max-w-md ll-card !p-8' => ! $compact])>
        @unless ($compact)
            <x-icon name="lock-closed" class="mx-auto h-8 w-8 text-gray-400" />
        @endunless
        <p class="mt-3 text-sm text-gray-600 dark:text-gray-400"
           x-text="$store.vault.configured ? @js($hint ?? __('vault.unlock_hint')) : @js(__('vault.setup_hint'))"></p>
        <x-button variant="primary" icon="lock-open" @click="$dispatch('vault-panel')" class="mt-5">
            <span x-text="$store.vault.configured ? @js(__('vault.unlock')) : @js(__('vault.setup'))"></span>
        </x-button>
    </div>
</template>

<template x-if="state === 'error'">
    <x-alert variant="error" role="alert" class="mx-auto max-w-md text-center {{ $compact ? 'mt-4' : 'mt-16' }}">
        <p>{{ __('common.load_failed') }}</p>
        <x-button variant="danger" size="sm" icon="arrow-path" @click="{{ $retry }}" class="mt-3">{{ __('common.retry') }}</x-button>
    </x-alert>
</template>
