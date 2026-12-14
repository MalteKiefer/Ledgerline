@props(['title' => __('common.sections')])

<button type="button" @click="$store.nav.toggleSidebar()"
    class="flex min-h-11 w-full items-center gap-2 rounded-xl border border-black/[0.06] bg-white px-3 text-sm font-medium text-gray-700 shadow-sm md:hidden dark:border-white/10 dark:bg-[#1c1c1e] dark:text-gray-300">
    <x-icon name="bars-3" class="h-4 w-4 text-gray-400 dark:text-gray-500" />
    {{ $trigger ?? $title }}
</button>
<aside {{ $attributes->class('hidden w-full shrink-0 space-y-4 self-start md:block') }}>
    {{ $slot }}
</aside>
<x-sheet side="left" store="sidebarOpen" :title="$title">
    <div class="space-y-4">{{ $slot }}</div>
</x-sheet>
