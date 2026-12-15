<x-layouts.app :title="__('bookmarks.title')">
  @php
      $viewBindings = [
          [
              'badHtml' => __('bookmarks.invalid_html'),
              'result' => __('bookmarks.import_result'),
              'saveFailed' => __('bookmarks.save_failed'),
              'deleteFolderConfirm' => __('bookmarks.delete_folder_confirm'),
              'subfolderPrompt' => __('bookmarks.subfolder_prompt'),
              'deleteConfirm' => __('bookmarks.delete_confirm'),
              'emptyTrashConfirm' => __('bookmarks.empty_trash_confirm'),
              'urlRequired' => __('bookmarks.url_required'),
          ],
      ];
  @endphp
  <div x-data="bookmarks($binding[0])" data-alpine-values="{{ json_encode($viewBindings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}">

    {{-- Zero-knowledge gate: bookmarks decrypt with the vault key. --}}
    @include('vault._panel', ['serverConfigured' => \App\Models\Vault::current() !== null])

    <x-vault-state />

    <template x-if="state === 'ready'">
      <div>
        <x-page-heading :title="__('bookmarks.title')">
            <x-slot:actions>
                <input hidden x-ref="html" type="file" accept=".htm,.html,text/html" @change="importHtml($event.target.files[0]); $event.target.value = ''">
                <x-button variant="secondary" @click="$refs.html.click()">{{ __('bookmarks.import_html') }}</x-button>
                <x-button variant="secondary" @click="exportHtml()">{{ __('bookmarks.export_html') }}</x-button>
                <x-button variant="primary" icon="plus" @click="newBookmark()">{{ __('bookmarks.new_bookmark') }}</x-button>
            </x-slot:actions>
        </x-page-heading>

        <x-alert variant="warning" x-show="error" x-cloak class="mt-4" x-text="error" />

        <div class="mt-6 flex flex-col gap-4 md:flex-row" style="min-height: calc(100vh - 18rem);">
            {{-- Sidebar --}}
        <x-module-sidebar class="md:w-64">
            @include('bookmarks._sidebar_content')
        </x-module-sidebar>

            {{-- Main --}}
            <section x-effect="refreshList(filtered, listPage)" class="min-w-0 flex-1">
                <div class="flex items-center gap-2">
                    <x-search-field x-model="query" :placeholder="__('bookmarks.search')" class="w-full" />
                    <x-button variant="danger" size="sm" icon="trash" class="shrink-0" x-show="view === 'trash' && trashCount" @click="emptyTrash()">{{ __('bookmarks.empty_trash') }}</x-button>
                </div>

                <ul class="mt-4 space-y-2">
                    <template x-for="b in listRows" :key="b.id">
                        <li class="flex items-start gap-3 rounded-xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] p-3 shadow-sm"
                            draggable="true" @dragstart="dragItem = { type: 'bookmark', id: b.id }" @dragend="dragItem = null" :class="dragItem && dragItem.type === 'bookmark' && dragItem.id === b.id ? 'opacity-50' : ''">
                            {{-- No server favicon fetch under zero-knowledge (it would
                                 leak the bookmarked domain to the server) — generic icon. --}}
                            <span class="mt-0.5 shrink-0 text-gray-400 dark:text-gray-500"><x-icon name="link" class="h-5 w-5" /></span>
                            <div class="min-w-0 flex-1">
                                <span class="flex items-center gap-1.5">
                                    <a :href="b.url" target="_blank" rel="noopener" @click="view === 'readlater' && markRead(b)" class="block truncate text-sm font-medium text-gray-900 dark:text-gray-100 hover:underline" x-text="b.title"></a>
                                </span>
                                <p class="truncate text-xs text-gray-400 dark:text-gray-500" x-text="b.url"></p>
                                <p x-show="b.description" class="truncate text-xs text-gray-500 dark:text-gray-400" x-text="b.description"></p>
                                <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                    {{-- Folder badge: which folder this bookmark is in --}}
                                    <template x-if="b.folderId && folderById(b.folderId)">
                                        <button type="button" @click="view = b.folderId; activeTag = ''" class="inline-flex items-center gap-1 rounded bg-gray-100 dark:bg-gray-800 px-1.5 py-0.5 text-[11px] text-gray-600 dark:text-gray-400 hover:bg-gray-200 dark:hover:bg-gray-700">
                                            <svg class="h-3 w-3 shrink-0" :style="folderById(b.folderId).color ? ('color:'+folderById(b.folderId).color) : ''" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" :d="folderIconPath(folderById(b.folderId).icon)" /></svg>
                                            <span x-text="folderById(b.folderId).name"></span>
                                        </button>
                                    </template>
                                    <template x-for="g in (b.tags ?? [])" :key="g"><button type="button" @click="activeTag = g" class="rounded bg-gray-100 dark:bg-gray-800 px-1.5 py-0.5 text-[11px] text-gray-600 dark:text-gray-400 hover:bg-gray-200" x-text="g"></button></template>
                                </div>
                            </div>
                            <div class="flex shrink-0 items-center gap-1">
                                <x-action-menu :aria-label="__('common.actions')">
                                    <x-action-menu-item icon="clock" @click="toggleReadLater(b)" x-bind:title="b.readLater ? $binding[0] : $binding[1]" data-alpine-values="{{ json_encode([__('bookmarks.read_later_remove'), __('bookmarks.read_later_add')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}">
                                        <span x-text="b.readLater ? $binding[0] : $binding[1]" data-alpine-values="{{ json_encode([__('bookmarks.read_later_remove'), __('bookmarks.read_later_add')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
                                    </x-action-menu-item>
                                    <x-action-menu-item icon="heart" @click="toggleFavorite(b)" x-bind:title="b.favorite ? $binding[0] : $binding[1]" data-alpine-values="{{ json_encode([__('bookmarks.unfavorite'), __('bookmarks.favorite')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}">
                                        <span x-text="b.favorite ? $binding[0] : $binding[1]" data-alpine-values="{{ json_encode([__('bookmarks.unfavorite'), __('bookmarks.favorite')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
                                    </x-action-menu-item>
                                    <x-action-menu-item icon="pencil" x-show="view !== 'trash'" @click="editBookmark(b)">{{ __('bookmarks.edit') }}</x-action-menu-item>
                                    <x-action-menu-item icon="trash" danger x-show="view !== 'trash'" @click="trash(b)">{{ __('bookmarks.to_trash') }}</x-action-menu-item>
                                    <x-action-menu-item icon="arrow-uturn-left" x-show="view === 'trash'" @click="restore(b)">{{ __('bookmarks.restore') }}</x-action-menu-item>
                                    <x-action-menu-item icon="x-mark" danger x-show="view === 'trash'" @click="remove(b)">{{ __('bookmarks.delete_forever') }}</x-action-menu-item>
                                </x-action-menu>
                            </div>
                        </li>
                    </template>
                </ul>
                <x-list-pagination />
                <x-list-empty filtered="query.trim() || activeTag || (view !== 'all' && view !== 'trash')" :message="__('bookmarks.empty')" class="px-4 py-8" x-show="! filtered.length" />
            </section>
        </div>
      </div>
    </template>

    {{-- Folder editor modal (create / subfolder / edit + colour + icon) --}}
    <template x-teleport="body">
        <x-dialog show="folderEditor.open" close="folderEditor.open = false" layer="z-[1050]">
            <div class="relative w-full max-w-sm rounded-2xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] p-6 shadow-xl">
                <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100" x-text="folderEditor.id ? $binding[0] : $binding[1]" data-alpine-values="{{ json_encode([__('bookmarks.folder_edit_title'), __('bookmarks.folder_new_title')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></h3>
                <div class="mt-4 space-y-4">
                    <label class="block text-sm">
                        <span class="text-gray-600 dark:text-gray-400">{{ __('bookmarks.folder_name') }}</span>
                        <input type="text" x-model="folderEditor.name" @keydown.enter="saveFolder()" autofocus class="mt-1 w-full rounded-md border-gray-300 dark:border-gray-700 text-sm shadow-sm focus:border-accent focus:ring-accent">
                    </label>
                    <div>
                        <span class="text-sm text-gray-600 dark:text-gray-400">{{ __('bookmarks.folder_color') }}</span>
                        <div class="mt-1 flex flex-wrap gap-2">
                            <button type="button" @click="folderEditor.color = ''" :class="! folderEditor.color ? 'ring-2 ring-offset-1 ring-gray-400' : ''" class="h-6 w-6 rounded-full border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800" title="{{ __('bookmarks.folder_none') }}"></button>
                            <template x-for="c in ['#ef4444','#f59e0b','#10b981','#3b82f6','#8b5cf6','#ec4899','#6b7280']" :key="c">
                                <button type="button" @click="folderEditor.color = c" :style="'background-color:'+c" :class="folderEditor.color === c ? 'ring-2 ring-offset-1 ring-gray-400' : ''" class="h-6 w-6 rounded-full"></button>
                            </template>
                        </div>
                    </div>
                    <div>
                        <span class="text-sm text-gray-600 dark:text-gray-400">{{ __('bookmarks.folder_icon') }}</span>
                        <div class="mt-1 flex flex-wrap items-center gap-1.5">
                            <template x-for="ic in allFolderIcons.slice(0, 11)" :key="ic">
                                <button type="button" @click="folderEditor.icon = ic" :class="folderEditor.icon === ic ? 'bg-gray-800 text-white' : 'text-gray-500 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800'" class="rounded p-1.5">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="1.7" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" :d="folderIconPath(ic)" /></svg>
                                </button>
                            </template>
                            {{-- Show the current icon too if it's beyond the first row --}}
                            <template x-if="folderEditor.icon && ! allFolderIcons.slice(0, 11).includes(folderEditor.icon)">
                                <button type="button" class="rounded bg-gray-800 p-1.5 text-white">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="1.7" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" :d="folderIconPath(folderEditor.icon)" /></svg>
                                </button>
                            </template>
                            <button type="button" @click="moreIconsOpen = true" class="rounded border border-dashed border-gray-300 dark:border-gray-700 px-2 py-1.5 text-xs text-gray-500 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-800">{{ __('bookmarks.more_icons') }}</button>
                        </div>
                    </div>
                </div>
                <div class="mt-5 flex justify-end gap-3">
                    <x-button variant="secondary" @click="folderEditor.open = false">{{ __('common.cancel') }}</x-button>
                    <x-button variant="primary" @click="saveFolder()">{{ __('common.save') }}</x-button>
                </div>
            </div>
        </x-dialog>
    </template>

    {{-- Full icon palette (secondary modal) --}}
    <template x-teleport="body">
        <x-dialog show="moreIconsOpen" close="moreIconsOpen = false" layer="z-[1060]">
            <div class="relative ll-dialog-wide rounded-2xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] p-6 shadow-xl">
                <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ __('bookmarks.all_icons') }}</h3>
                <div class="mt-4 grid max-h-[60vh] grid-cols-6 gap-1.5 overflow-y-auto sm:grid-cols-8">
                    <button type="button" @click="folderEditor.icon = ''; moreIconsOpen = false" :class="! folderEditor.icon ? 'bg-gray-800 text-white' : 'text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800'" class="flex aspect-square items-center justify-center rounded" title="{{ __('bookmarks.folder_none') }}">
                        <x-icon name="x-mark" class="h-5 w-5" />
                    </button>
                    <template x-for="ic in allFolderIcons" :key="ic">
                        <button type="button" @click="folderEditor.icon = ic; moreIconsOpen = false" :class="folderEditor.icon === ic ? 'bg-gray-800 text-white' : 'text-gray-500 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800'" class="flex aspect-square items-center justify-center rounded">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" :d="folderIconPath(ic)" /></svg>
                        </button>
                    </template>
                </div>
                <div class="mt-5 flex justify-end">
                    <x-button variant="secondary" @click="moreIconsOpen = false">{{ __('common.close') }}</x-button>
                </div>
            </div>
        </x-dialog>
    </template>

    {{-- Editor modal --}}
    <template x-teleport="body">
        <x-dialog show="editorOpen" close="closeEditor()" layer="z-[1050]">
            <div class="relative flex max-h-[92vh] ll-dialog-wide flex-col rounded-2xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] shadow-xl" x-show="editing">
                <div class="flex items-center justify-between border-b border-gray-100 dark:border-gray-800 px-5 py-3">
                    <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100" x-text="editing?.id ? $binding[0] : $binding[1]" data-alpine-values="{{ json_encode([__('bookmarks.edit_title'), __('bookmarks.add_title')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></h3>
                    <x-icon-button name="x-mark" tone="gray" size="sm" @click="closeEditor()" aria-label="{{ __('bookmarks.cancel') }}" />
                </div>
                <div class="min-h-0 flex-1 space-y-4 overflow-auto p-5" x-show="editing">
                    <div>
                        <label for="bookmark-url" class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('bookmarks.url') }}</label>
                        {{-- No server metadata prefill (the URL is sealed); type it. --}}
                        <input type="url" id="bookmark-url" x-model="editing.url" placeholder="https://…" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-accent focus:ring-accent sm:text-sm">
                    </div>
                    <div>
                        <label for="bookmark-title" class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('bookmarks.field_title') }}</label>
                        <input type="text" id="bookmark-title" x-model="editing.title" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-accent focus:ring-accent sm:text-sm">
                    </div>
                    <div>
                        <label for="bookmark-description" class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('bookmarks.description') }}</label>
                        <textarea id="bookmark-description" x-model="editing.description" rows="3" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-accent focus:ring-accent sm:text-sm"></textarea>
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label for="bookmark-folder" class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('bookmarks.field_folder') }}</label>
                            <select id="bookmark-folder" x-model="editing.folderId" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-accent focus:ring-accent sm:text-sm">
                                <option :value="null">{{ __('bookmarks.no_folder') }}</option>
                                <template x-for="f in folders" :key="f.id"><option :value="f.id" x-text="f.name"></option></template>
                            </select>
                        </div>
                        <div>
                            <label for="bookmark-tags" class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('bookmarks.tags') }}</label>
                            <x-tag-field input-id="bookmark-tags" :placeholder="__('bookmarks.tags_placeholder')" />
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-4">
                        <label class="flex items-center gap-2">
                            <input type="checkbox" x-model="editing.favorite" class="rounded border-gray-300 text-gray-800 focus:ring-accent">
                            <span class="text-sm text-gray-700 dark:text-gray-300">{{ __('bookmarks.field_favorite') }}</span>
                        </label>
                        <label class="flex items-center gap-2">
                            <input type="checkbox" x-model="editing.readLater" class="rounded border-gray-300 text-gray-800 focus:ring-accent">
                            <span class="text-sm text-gray-700 dark:text-gray-300">{{ __('bookmarks.read_later') }}</span>
                        </label>
                    </div>
                </div>
                <div class="flex items-center justify-end gap-3 border-t border-gray-100 dark:border-gray-800 px-5 py-3">
                    <x-button variant="secondary" @click="closeEditor()">{{ __('bookmarks.cancel') }}</x-button>
                    <x-button variant="primary" @click="saveBookmark()">{{ __('bookmarks.save') }}</x-button>
                </div>
            </div>
        </x-dialog>
    </template>
  </div>
</x-layouts.app>
