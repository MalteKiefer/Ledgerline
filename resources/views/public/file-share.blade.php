<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('files.share_page_title') }} — Ledgerline</title>
    <style>[x-cloak]{display:none!important}</style>
    @vite(['resources/css/app.css', 'resources/js/share.js'])
</head>
<body class="h-full bg-gray-100 dark:bg-gray-950 text-gray-900 dark:text-gray-100 antialiased">
  <div x-data="shareViewer" data-share-kind="file"
        data-meta-url="{{ route('public.share.meta', $token, absolute: false) }}"
        data-manifest-url="{{ route('public.share.manifest', $token, absolute: false) }}"
        data-blob-base="{{ route('public.share.show', $token, absolute: false) }}/blob"
        data-no-key="{{ __('files.share_err_no_key') }}"
        data-bad-key="{{ __('files.share_err_bad_key') }}"
        data-wrong-password="{{ __('files.share_err_wrong_password') }}"
        data-expired="{{ __('gallery.share_expired') }}"
        data-notfound="{{ __('gallery.share_not_found') }}"
        data-failed="{{ __('files.share_error') }}"
        data-items="{{ __('files.share_items') }}"
        data-preview="{{ __('files.preview') }}" x-cloak>

    <header class="border-b border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e]">
      <div class="mx-auto flex max-w-[1700px] items-center justify-between px-4 py-3">
        <span class="text-sm font-semibold tracking-tight">Ledgerline</span>
        <span x-show="state === 'ready' && shareName" x-cloak class="truncate text-sm text-gray-500 dark:text-gray-400" x-text="shareName"></span>
      </div>
    </header>

    <main class="mx-auto max-w-[1700px] px-4 py-8">
      <div x-show="state === 'boot'" class="flex items-center justify-center py-24">
        <x-icon name="arrow-path" class="h-6 w-6 animate-spin text-gray-400" />
      </div>

      <template x-if="state === 'notfound' || state === 'expired' || state === 'error'">
        <div class="mx-auto mt-16 flex max-w-md flex-col items-center rounded-2xl border border-dashed border-gray-300 dark:border-gray-700 p-12 text-center">
          <div class="flex h-14 w-14 items-center justify-center rounded-full bg-gray-100 dark:bg-gray-800"><x-icon name="lock-closed" class="h-7 w-7 text-gray-400" /></div>
          <p class="mt-4 text-sm text-gray-600 dark:text-gray-300"
             x-text="shareError"></p>
        </div>
      </template>

      <template x-if="state === 'password'">
        <form @submit.prevent="unlock()" class="mx-auto mt-16 flex max-w-sm flex-col items-center rounded-2xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] p-8 text-center shadow-sm">
          <div class="flex h-12 w-12 items-center justify-center rounded-full bg-gray-100 dark:bg-gray-800"><x-icon name="lock-closed" class="h-6 w-6 text-gray-400" /></div>
          <p class="mt-4 text-sm text-gray-600 dark:text-gray-300">{{ __('gallery.share_password_prompt') }}</p>
          <label for="public-share-password" class="mt-4 self-start text-sm font-medium">{{ __('gallery.share_password_label') }}</label>
          <input id="public-share-password" type="password" x-model="password" autocomplete="off" class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent">
          <p x-show="error" x-cloak class="mt-2 text-xs text-red-600 dark:text-red-400" x-text="error"></p>
          <x-button variant="primary" type="submit" ::disabled="unlocking || ! password" class="mt-4 w-full">{{ __('gallery.share_unlock') }}</x-button>
        </form>
      </template>

      {{-- Single file or a browsable folder tree (structure preserved) --}}
      <div x-show="state === 'ready'" x-cloak>
        {{-- Breadcrumb (folder shares only) --}}
        <nav x-show="isFolder" class="mb-3 flex flex-wrap items-center gap-1 text-sm text-gray-500 dark:text-gray-400">
          <button type="button" @click="goTo('')" class="rounded px-1.5 py-0.5 hover:bg-gray-200/60 dark:hover:bg-gray-800" :class="cwd === '' ? 'font-medium text-gray-900 dark:text-gray-100' : ''" x-text="shareName || '/'"></button>
          <template x-for="(c, i) in crumbs" :key="c.path">
            <span class="flex items-center gap-1">
              <span class="text-gray-300 dark:text-gray-600">/</span>
              <button type="button" @click="goTo(c.path)" class="rounded px-1.5 py-0.5 hover:bg-gray-200/60 dark:hover:bg-gray-800" :class="i === crumbs.length - 1 ? 'font-medium text-gray-900 dark:text-gray-100' : ''" x-text="c.name"></button>
            </span>
          </template>
        </nav>

        <template x-if="! allFiles.length"><x-empty-state class="mt-16">{{ __('files.share_empty') }}</x-empty-state></template>
        <template x-if="allFiles.length && ! subfolders.length && ! filesHere.length"><x-empty-state class="mt-16">{{ __('gallery.album_empty') }}</x-empty-state></template>

        <ul x-show="subfolders.length || filesHere.length" class="divide-y divide-gray-100 dark:divide-gray-800 overflow-hidden rounded-2xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e]">
          {{-- Subfolders first --}}
          <template x-for="name in subfolders" :key="'d:' + name">
            <li>
              <button type="button" @click="enterFolder(name)" class="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-accent/5">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-white shadow-sm" style="background:#3b9fd6"><x-icon name="folder" class="h-5 w-5" /></span>
                <span class="min-w-0 flex-1">
                  <span class="block truncate text-sm font-medium text-gray-900 dark:text-gray-100" x-text="name"></span>
                  <span class="block text-xs text-gray-400" x-text="folderDescription(name)"></span>
                </span>
                <x-icon name="chevron-right" class="h-4 w-4 shrink-0 text-gray-300 dark:text-gray-600" />
              </button>
            </li>
          </template>
          {{-- Files in this folder --}}
          <template x-for="f in filesHere" :key="f.ref">
            <li class="flex items-center gap-3 px-4 py-3 hover:bg-accent/5">
              <button type="button" @click="open(f)" class="flex min-w-0 flex-1 items-center gap-3 text-left">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-gray-100 dark:bg-gray-800" x-init="thumbFor(f)">
                  <img x-show="isImage(f) && thumbs[f.ref]" :src="thumbs[f.ref]" class="h-full w-full object-cover">
                  <x-icon x-show="! (isImage(f) && thumbs[f.ref])" name="document" class="h-5 w-5 text-gray-400" />
                </span>
                <span class="min-w-0">
                  <span class="block truncate text-sm font-medium text-gray-900 dark:text-gray-100" x-text="f.name"></span>
                  <span class="block truncate text-xs text-gray-400" x-text="fmtSize(f.size)"></span>
                </span>
              </button>
              <button type="button" @click="download(f)" title="{{ __('files.share_download') }}" class="shrink-0 rounded-lg p-2 text-gray-500 hover:bg-gray-100 hover:text-gray-800 dark:hover:bg-gray-800 dark:hover:text-gray-200"><x-icon name="arrow-down-tray" class="h-5 w-5" /></button>
            </li>
          </template>
        </ul>
      </div>
    </main>

    {{-- Preview --}}
    <x-media-viewer>
      <button type="button" aria-label="{{ __('common.close') }}" @click="closeViewer()" class="absolute right-4 top-4 z-10 text-white/70 hover:text-white"><x-icon name="x-mark" class="h-7 w-7" /></button>
      <button type="button" x-show="viewer.file" @click="download(viewer.file)" title="{{ __('files.share_download') }}" class="absolute right-16 top-4 z-10 text-white/70 hover:text-white"><x-icon name="arrow-down-tray" class="h-6 w-6" /></button>
      <div class="flex flex-1 items-center justify-center p-4" @click.self="closeViewer()">
        <template x-if="viewer.kind === 'image'"><img :src="viewer.src" class="max-h-full max-w-full object-contain"></template>
        <template x-if="viewer.kind === 'pdf'"><div class="h-full w-full" x-effect="syncPdfPreview($el, viewer.src)"></div></template>
      </div>
    </x-media-viewer>
  </div>
</body>
</html>
