{{-- A 3-dot (ellipsis) actions dropdown. Put multi-action button clusters in here for a
     consistent, compact header across every module. Slot holds <x-action-menu-item> rows
     (or <a>/<button>); clicking any item closes the menu (the container catches the bubble).

     The popover uses the browser's top layer to escape clipping while staying in
     the dialog's DOM and keyboard order. It closes when the trigger moves.

     Usage:
       <x-action-menu :aria-label="__('common.actions')">
         <x-action-menu-item icon="pencil" @click="rename()">{{ __('...') }}</x-action-menu-item>
         <x-action-menu-item icon="trash" danger @click="remove()">{{ __('common.delete') }}</x-action-menu-item>
       </x-action-menu>
--}}
@props(['align' => 'right', 'icon' => 'ellipsis', 'width' => 'w-52'])
<div {{ $attributes->except('aria-label')->class('shrink-0') }}
     x-data="{ menuOpen: false,
        place() {
            const trigger = $refs.amTrigger.getBoundingClientRect();
            const panel = $refs.amPanel;
            const viewportWidth = document.documentElement.clientWidth;
            const viewportHeight = document.documentElement.clientHeight;
            panel.style.maxWidth = Math.max(0, viewportWidth - 16) + 'px';
            panel.style.maxHeight = Math.max(0, viewportHeight - 16) + 'px';
            const { width, height } = panel.getBoundingClientRect();
            const x = $binding[0] ? trigger.left : trigger.right - width;
            const below = trigger.bottom + 4;
            const maxTop = viewportHeight - height - 8;
            panel.style.inset = 'auto';
            panel.style.left = Math.max(8, Math.min(x, viewportWidth - width - 8)) + 'px';
            panel.style.top = Math.max(8, Math.min(below <= maxTop ? below : trigger.top - height - 4, maxTop)) + 'px';
        },
        closeMenu(restoreFocus = false) {
            if (!this.menuOpen) return;
            this.menuOpen = false;
            const panel = $refs.amPanel;
            if (typeof panel.hidePopover === 'function' && panel.matches(':popover-open')) panel.hidePopover();
            panel.style.visibility = '';
            if (restoreFocus) $refs.amTrigger.focus({ preventScroll: true });
        },
        toggleMenu() {
            if (this.menuOpen) return this.closeMenu(true);
            this.menuOpen = true;
            this.$nextTick(() => {
                if (!this.menuOpen) return;
                const panel = $refs.amPanel;
                panel.style.visibility = 'hidden';
                panel.showPopover?.();
                requestAnimationFrame(() => {
                    if (!this.menuOpen) return;
                    this.place();
                    panel.style.visibility = '';
                    const first = Array.from(panel.querySelectorAll('button, a[href], [tabindex]'))
                        .find(el => el.tabIndex >= 0 && !el.matches(':disabled') && el.getClientRects().length);
                    first?.focus({ preventScroll: true });
                });
            });
        }
     }" data-alpine-values="{{ json_encode([$align === 'left'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}">
    <x-icon-button x-ref="amTrigger" :name="$icon" tone="gray" size="sm" @click="toggleMenu()" ::aria-expanded="menuOpen"
        @keydown.escape="if (menuOpen) { $event.stopPropagation(); closeMenu(true) }"
        {{ $attributes->only('aria-label') }} />
    <div x-ref="amPanel" x-show="menuOpen" x-cloak popover="manual"
         @click.outside="if (! $refs.amTrigger?.contains($event.target)) closeMenu()"
         @click="closeMenu(true)" @keydown.escape.stop.prevent="closeMenu(true)"
         @focusout="if ($event.relatedTarget && ! $root.contains($event.relatedTarget)) closeMenu()"
         @scroll.window="closeMenu()" @resize.window="closeMenu()"
         class="fixed inset-auto m-0 z-[1600] {{ $width }} max-w-[calc(100vw-1rem)] max-h-[calc(100dvh-1rem)] overflow-y-auto rounded-xl border border-black/[0.08] dark:border-white/10 bg-white dark:bg-[#1c1c1e] py-1 shadow-xl">
        {{ $slot }}
    </div>
</div>
