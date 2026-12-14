<div x-show="viewer.open" x-cloak x-dialog="viewer.open" role="dialog" aria-modal="true"
     aria-label="{{ __('files.preview') }}" tabindex="-1" @keydown.escape.stop="closeViewer()"
     class="fixed inset-0 z-[950] flex bg-black/90 outline-none" @click.self="closeViewer()">
    {{ $slot }}
</div>
