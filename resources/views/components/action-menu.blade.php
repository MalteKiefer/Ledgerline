{{-- A 3-dot (ellipsis) actions dropdown. Put multi-action button clusters in here for a
     consistent, compact header across every module. Slot holds <x-action-menu-item> rows
     (or <a>/<button>); clicking any item closes the menu (the container catches the bubble).

     The panel is TELEPORTED to <body> and positioned `fixed` at the trigger, so it is never
     clipped by an ancestor with `overflow-hidden`/`overflow-x-auto` (e.g. a scrollable list
     card — the last rows' menus used to get cut off at the table's bottom edge). Closes on
     outside-click and on window scroll (the fixed panel doesn't follow the trigger).

     Usage:
       <x-action-menu :aria-label="__('common.actions')">
         <x-action-menu-item icon="pencil" @click="rename()">{{ __('...') }}</x-action-menu-item>
         <x-action-menu-item icon="trash" danger @click="remove()">{{ __('common.delete') }}</x-action-menu-item>
       </x-action-menu>
--}}
@props(['align' => 'right', 'icon' => 'ellipsis', 'width' => 'w-52'])
<div {{ $attributes->except('aria-label')->class('shrink-0') }}
     x-data="{ menuOpen: false, left: 0, top: 0,
        place() {
            const trigger = $refs.amTrigger.getBoundingClientRect();
            const { width, height } = $refs.amPanel.getBoundingClientRect();
            const x = {{ $align === 'left' ? 'trigger.left' : 'trigger.right - width' }};
            this.left = Math.max(8, Math.min(x, innerWidth - width - 8));
            this.top = trigger.bottom + height + 12 <= innerHeight ? trigger.bottom + 4 : Math.max(8, trigger.top - height - 4);
        },
        toggleMenu() {
            this.menuOpen = !this.menuOpen;
            if (!this.menuOpen) return;
            $refs.amTrigger.focus({ preventScroll: true });
            this.$nextTick(() => requestAnimationFrame(() => { if (this.menuOpen) this.place(); }));
        }
     }">
    <x-icon-button x-ref="amTrigger" :name="$icon" tone="gray" size="sm" @click="toggleMenu()" ::aria-expanded="menuOpen"
        @keydown.escape="if (menuOpen) { $event.stopPropagation(); menuOpen = false }"
        {{ $attributes->only('aria-label') }} />
    <template x-teleport="body">
        <div x-ref="amPanel" x-show="menuOpen" x-cloak
             @click.outside="if (! $refs.amTrigger?.contains($event.target)) menuOpen = false"
             @click="menuOpen = false" @keydown.escape.stop="menuOpen = false; $refs.amTrigger.focus()"
             @scroll.window="menuOpen = false" @resize.window="menuOpen = false"
             class="fixed z-[1600] {{ $width }} max-w-[calc(100vw-1rem)] max-h-[calc(100dvh-1rem)] overflow-y-auto rounded-xl border border-black/[0.08] dark:border-white/10 bg-white dark:bg-[#1c1c1e] py-1 shadow-xl"
             :style="{ top: top + 'px', left: left + 'px' }">
            {{ $slot }}
        </div>
    </template>
</div>
