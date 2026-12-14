@props(['user', 'size' => 'h-8 w-8'])

@php
    $initial = strtoupper(mb_substr($user->name ?? '?', 0, 1));
    $initialClasses = $size.' inline-flex items-center justify-center rounded-full bg-gray-300 text-sm font-medium text-gray-700 dark:text-gray-300';
@endphp

<span x-data class="inline-flex">
    <img x-show="$store.privateAvatar.has" x-cloak :src="$store.privateAvatar.src" alt="{{ $user->name }}"
         {{ $attributes->merge(['class' => $size.' rounded-full object-cover']) }}>
    <span x-show="!$store.privateAvatar.has" aria-hidden="true" class="{{ $initialClasses }}">{{ $initial }}</span>
</span>
