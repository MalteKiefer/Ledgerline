@props(['placeholder', 'busy' => null])

<label {{ $attributes->only('class')->class('relative block min-w-0') }}>
    <span class="sr-only">{{ $placeholder }}</span>
    <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-400">
        @if ($busy)
            <x-icon name="arrow-path" x-cloak x-show="{{ $busy }}" class="h-4 w-4 animate-spin" />
            <x-icon name="magnifying-glass" x-show="!({{ $busy }})" class="h-4 w-4" />
        @else
            <x-icon name="magnifying-glass" class="h-4 w-4" />
        @endif
    </span>
    <input type="search" placeholder="{{ $placeholder }}" {{ $attributes->except('class') }}
        class="block w-full rounded-xl border-gray-300 bg-white py-2 pl-9 pr-3 text-sm text-gray-900 shadow-sm focus:border-accent focus:ring-accent dark:border-gray-700 dark:bg-[#1c1c1e] dark:text-gray-100">
</label>
