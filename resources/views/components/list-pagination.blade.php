<div x-show="listPages > 1" x-cloak class="flex items-center justify-between gap-2 px-3 py-2 text-sm">
    <x-button variant="secondary" size="sm" ::disabled="listCurrentPage <= 1" @click="listPage = listCurrentPage - 1">
        {{ __('common.previous') }}
    </x-button>
    <output x-text="listCurrentPage + ' / ' + listPages"></output>
    <x-button variant="secondary" size="sm" ::disabled="listCurrentPage >= listPages" @click="listPage = listCurrentPage + 1">
        {{ __('common.next') }}
    </x-button>
</div>
