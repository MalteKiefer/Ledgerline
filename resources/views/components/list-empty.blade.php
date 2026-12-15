@props(['filtered', 'message'])

<x-empty-state {{ $attributes }}>
    <span x-text="({{ $filtered }}) ? $binding[0] : (view === 'trash' ? $binding[1] : $binding[2])" data-alpine-values="{{ json_encode([__('gallery.no_results'), __('files.trash_empty'), $message], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
</x-empty-state>
