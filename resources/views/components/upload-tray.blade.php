@props(['gallery' => false])

@php
    $jobs = $gallery ? [
        ['progress.active', 'gallery.jobs_processing', 'progress'],
        ['peopleScanning', 'gallery.jobs_analyze', 'peopleProgress'],
        ['dupScanning', 'gallery.duplicates', 'dupProgress'],
    ] : [
        ['extractProgress', 'files.extract_all', 'extractProgress'],
        ['dl.active', 'files.decrypting', null],
    ];
    $busy = implode(' || ', array_column($jobs, 0));
@endphp

<template x-if="state === 'ready' && (uploads.length || {{ $busy }} {{ $gallery ? '|| failedCount' : '' }})">
    <aside data-upload-tray x-toast-offset x-data="{ minimized: false }" aria-label="{{ __('gallery.jobs') }}"
        class="fixed bottom-4 right-4 z-[860] w-80 max-w-[calc(100vw-2rem)] overflow-hidden rounded-2xl border border-black/[0.06] bg-white text-xs text-gray-700 shadow-xl dark:border-white/10 dark:bg-[#1c1c1e] dark:text-gray-200">
        <div class="flex items-center px-4">
            <button type="button" class="flex flex-1 items-center gap-2 py-3 text-sm font-semibold" @click="minimized = !minimized" :aria-expanded="!minimized">
                {{ __('gallery.jobs') }}
                <span x-show="minimized && uploads.length" class="text-xs font-medium tabular-nums text-gray-500 dark:text-gray-400" x-text="(uploadsDone - uploadErrorCount) + ' / ' + uploads.length"></span>
                <span x-show="minimized && uploadErrorCount" role="status" class="text-xs text-red-600 dark:text-red-400">
                    <span x-text="uploadErrorCount"></span> {{ __('gallery.failed_label') }}
                </span>
                <span class="ml-auto" :class="{ 'rotate-180': minimized }"><x-icon name="chevron-down" class="h-4 w-4" /></span>
            </button>
            <button type="button" x-show="uploads.length && !uploading && !({{ $busy }})" @click="dismissUploads()"
                aria-label="{{ __('files.upload_dismiss') }}" class="pl-3 py-3"><x-icon name="x-mark" class="h-4 w-4" /></button>
        </div>
        <div x-show="!minimized" class="max-h-[60vh] space-y-3 overflow-y-auto border-t border-gray-100 px-4 py-3 dark:border-gray-800">
            @foreach (array_merge([['uploads.length', 'files.upload', 'uploads']], $jobs) as [$active, $label, $job])
                @php
                    $done = $job === 'uploads' ? 'uploadsDone' : "$job.done";
                    $total = $job === 'uploads' ? 'uploads.length' : "$job.total";
                @endphp
                <template x-if="{{ $active }}">
                    <div class="space-y-1">
                        <div class="flex justify-between font-medium">
                            {{ __($label) }}
                            @if ($job)
                                <span class="tabular-nums" x-text="{{ $total }} ? {{ $done }} + ' / ' + {{ $total }} : ''"></span>
                            @endif
                        </div>
                        <progress aria-label="{{ __($label) }}" class="ll-progress"
                            @if ($job) :max="{{ $total }} || 1" :value="{{ $total }} ? {{ $done }} : null" @endif></progress>
                    </div>
                </template>
            @endforeach
            @if ($gallery)
                <div x-show="failedCount && !progress.active" class="flex items-center justify-between rounded-lg bg-amber-50 p-2 text-amber-800 dark:bg-amber-900/20 dark:text-amber-300">
                    <span><span x-text="failedCount"></span> {{ __('gallery.failed_label') }}</span>
                    <button type="button" @click="retryFailed()" class="font-semibold underline">{{ __('gallery.retry_failed') }}</button>
                </div>
            @endif
            <div x-show="uploads.length" class="max-h-44 space-y-2.5 overflow-y-auto">
                <template x-for="(u, i) in uploads" :key="i">
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <span class="truncate" :title="u.name" x-text="u.name"></span>
                            <span class="shrink-0 tabular-nums">
                                <span x-show="u.state === 'pending'">…</span>
                                <span x-show="u.state === 'uploading'" x-text="u.progress + '%'"></span>
                                <span x-show="u.state === 'done'" role="img" aria-label="{{ __('files.upload_done') }}"><x-icon name="check" class="h-4 w-4 text-green-600 dark:text-green-400" /></span>
                                <span x-show="u.state === 'duplicate'">{{ __('gallery.duplicate_skipped') }}</span>
                                <span x-show="u.state === 'error'" role="img" aria-label="{{ __('files.upload_failed') }}"><x-icon name="x-mark" class="h-4 w-4 text-red-500" /></span>
                            </span>
                        </div>
                        <progress x-show="u.state === 'uploading'" :aria-label="u.name" max="100" :value="u.progress"
                            class="mt-1 ll-progress"></progress>
                        <template x-if="u.state === 'error' && typeof u.retry === 'function'">
                            <button type="button" class="mt-1 float-right ml-2 font-semibold text-accent underline" @click="u.retry()">{{ __('gallery.retry_failed') }}</button>
                        </template>
                        <p x-show="u.state === 'error' && u.error" class="mt-1 break-words text-red-600 dark:text-red-400" x-text="u.error"></p>
                    </div>
                </template>
            </div>
        </div>
    </aside>
</template>
