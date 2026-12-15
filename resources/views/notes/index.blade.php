<x-layouts.app :title="__('notes.title')">
  <div x-data="notes({
        saveFailed: $binding[0],
        deleteConfirm: $binding[1],
        emptyTrashConfirm: $binding[2],
     })" data-alpine-values="{{ json_encode([__('notes.save_failed'), __('notes.delete_confirm'), __('notes.empty_trash_confirm')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}">

    {{-- Zero-knowledge gate: notes decrypt with the vault key. --}}
    @include('vault._panel', ['serverConfigured' => \App\Models\Vault::current() !== null])

    <x-vault-state />

    <template x-if="state === 'ready'">
      <div class="flex h-[calc(100dvh-11rem)] gap-4 md:h-[calc(100vh-10rem)]">
        {{-- List pane (full screen on mobile until a note is opened) --}}
        <aside class="w-full flex-col ll-card !p-0 overflow-hidden md:w-80 md:shrink-0"
            :class="current ? 'hidden md:flex' : 'flex'">
            <div class="flex items-center gap-2 border-b border-gray-100 dark:border-gray-800 p-3">
                <x-search-field data-notes-search x-model.debounce.75ms="query" @input="resultLimit = 50" :placeholder="__('notes.search')" class="w-full" />
                <x-button variant="primary" icon="plus" class="shrink-0 !gap-0" title="{{ __('notes.new_note') }}" @click="newNote()"></x-button>
            </div>
            <div class="flex flex-wrap items-center gap-3 border-b border-gray-100 dark:border-gray-800 px-3 py-2 text-xs">
                <button type="button" @click="resultLimit = 50; view = 'active'" :class="view === 'active' ? 'font-semibold text-gray-900 dark:text-gray-100' : 'text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300'">{{ __('notes.active') }}</button>
                <button type="button" @click="resultLimit = 50; view = 'trash'" :class="view === 'trash' ? 'font-semibold text-gray-900 dark:text-gray-100' : 'text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300'">{{ __('notes.trash') }} (<span x-text="trashCount"></span>)</button>
                <x-button variant="danger" size="sm" icon="trash" class="ml-auto" x-show="view === 'trash' && trashCount" @click="emptyTrash()">{{ __('notes.empty_trash') }}</x-button>
            </div>
            <div x-show="allTags.length" class="flex flex-wrap gap-1 border-b border-gray-100 dark:border-gray-800 p-2">
                <template x-for="t in allTags" :key="t">
                    <button type="button" @click="resultLimit = 50; activeTag = (activeTag === t ? '' : t)" class="rounded px-2 py-0.5 text-xs" :class="activeTag === t ? 'bg-accent text-white' : 'bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-300 hover:bg-gray-200'" x-text="t"></button>
                </template>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto" x-data="{ matches: [] }" x-effect="matches = filtered">
                <template x-for="n in matches.slice(0, resultLimit)" :key="n.id">
                    <button type="button" data-note-result @click="open(n)" class="block w-full border-b border-gray-50 px-4 py-3 text-left hover:bg-accent/5" :class="currentId === n.id ? 'bg-accent/5' : ''">
                        <span class="flex items-center gap-2">
                            <x-icon name="bookmark-solid" class="h-3.5 w-3.5 shrink-0 text-gray-500 dark:text-gray-400" x-show="n.pinned" x-cloak />
                            <span class="truncate text-sm font-medium text-gray-900 dark:text-gray-100" x-text="n.title || $binding[0]" data-alpine-values="{{ json_encode([__('notes.untitled')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
                        </span>
                        <span class="mt-0.5 block truncate text-xs text-gray-500 dark:text-gray-400" x-text="excerpt(n)"></span>
                    </button>
                </template>
                <button type="button" class="block w-full py-3 text-sm text-accent" x-show="matches.length > resultLimit" @click="resultLimit += 50">{{ __('common.show_more') }}</button>
                <x-list-empty filtered="query.trim() || activeTag" :message="__('notes.empty')" class="px-4 py-8" x-show="! matches.length" />
            </div>
        </aside>

        {{-- Editor pane (shown alone on mobile once a note is open) --}}
        <section class="min-w-0 flex-1" :class="current ? '' : 'hidden md:block'">
            <template x-if="! current">
                <div class="flex h-full items-center justify-center rounded-lg border border-dashed border-gray-300 dark:border-gray-700 text-sm text-gray-400 dark:text-gray-500">{{ __('notes.pick_note') }}</div>
            </template>
            <template x-if="current">
              <div class="flex h-full flex-col gap-3 lg:flex-row">
                <div class="flex min-w-0 flex-1 flex-col ll-card">
                    <button type="button" @click="currentId = null"
                        class="mb-2 inline-flex min-h-11 w-max items-center gap-1 text-sm text-gray-600 dark:text-gray-400 md:hidden">
                        <x-icon name="chevron-left" class="h-4 w-4" />{{ __('common.back') }}
                    </button>
                    <div class="flex items-center gap-2">
                        <input type="text" x-model="current.title" @input="save()" placeholder="{{ __('notes.title_placeholder') }}" class="w-full border-0 border-b border-gray-100 px-0 text-lg font-semibold text-gray-900 focus:border-accent focus:ring-accent">
                        <x-action-menu :aria-label="__('common.actions')">
                            <x-action-menu-item icon="bookmark" x-show="! current?.pinned" @click="togglePin(current)">{{ __('notes.pin') }}</x-action-menu-item>
                            <x-action-menu-item icon="bookmark-solid" x-show="current?.pinned" @click="togglePin(current)">{{ __('notes.unpin') }}</x-action-menu-item>
                            <x-action-menu-item icon="arrow-uturn-left" x-show="view === 'trash'" @click="restore(current)">{{ __('notes.restore') }}</x-action-menu-item>
                            <x-action-menu-item icon="trash" danger x-show="view === 'trash'" @click="remove(current)">{{ __('notes.delete_forever') }}</x-action-menu-item>
                            <x-action-menu-item icon="trash" danger x-show="view !== 'trash'" @click="trash(current)">{{ __('notes.to_trash') }}</x-action-menu-item>
                        </x-action-menu>
                    </div>
                    <x-tag-field commit="save()" :placeholder="__('notes.tags_placeholder')" />
                    <textarea x-model="current.content" @input="save(); schedulePreview()" placeholder="{{ __('notes.content') }}" class="mt-3 min-h-0 w-full flex-1 rounded-md border-gray-300 font-mono text-sm shadow-sm focus:border-accent focus:ring-accent"></textarea>
                </div>

                {{-- Rendered preview (client-side markdown, DOMPurify-sanitised) --}}
                <div class="min-w-0 flex-1 overflow-y-auto ll-card lg:max-w-md">
                    <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">{{ __('notes.preview') }}</p>
                    {{-- github-markdown-css styles .markdown-body (imported in app.js);
                         Tailwind preflight strips raw <h1>/<strong>/lists otherwise.
                         markdown-body brings its own GitHub light styling + bg. --}}
                    <div class="markdown-body rounded-md p-3 text-sm" x-preview-html="previewHtml"></div>
                </div>
              </div>
            </template>
        </section>
      </div>
    </template>
  </div>
</x-layouts.app>
