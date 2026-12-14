@props(['filtered', 'message'])

<x-empty-state {{ $attributes }}>
    <span x-text="({{ $filtered }}) ? @js(__('gallery.no_results')) : (view === 'trash' ? @js(__('files.trash_empty')) : @js($message))"></span>
</x-empty-state>
