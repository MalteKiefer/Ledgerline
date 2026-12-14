@props(['show', 'close' => null, 'layer' => 'z-[1100]', 'position' => 'items-center', 'shade' => 'bg-gray-900/50'])
<div {{ $attributes }} x-show="{{ $show }}" x-cloak x-dialog="{{ $show }}" role="dialog" aria-modal="true" tabindex="-1"
     class="fixed inset-0 {{ $layer }} flex {{ $position }} justify-center overflow-y-auto p-4 outline-none"
     @keydown.escape.stop="{{ $close }}">
    <div class="absolute inset-0 {{ $shade }}" @mousedown.prevent @if ($close) @click="{{ $close }}" @endif></div>
    {{ $slot }}
</div>
