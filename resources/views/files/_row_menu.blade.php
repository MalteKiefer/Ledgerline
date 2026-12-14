<x-action-menu :aria-label="__('files.actions')">
    <x-action-menu-item icon="arrow-down-tray" x-show="row.kind === 'folder' && !row.shared && !_isSharedContext()" @click="downloadFolder(row)">{{ __('files.folder_zip') }}</x-action-menu-item>
    <x-action-menu-item icon="arrow-down-tray" x-show="row.kind === 'file'" @click="download(row)">{{ __('files.download') }}</x-action-menu-item>
    <x-action-menu-item icon="arrow-down-tray" x-show="row.kind === 'file' && ! row.sharedVaultId && ! _isSharedContext()" @click="exportDocument(row)">{{ __('common.paperless_export.label') }}</x-action-menu-item>
    <x-action-menu-item icon="info" @click="openInfo(row)">{{ __('files.info') }}</x-action-menu-item>
    {{-- Unified share (people + public link): personal context only --}}
    <x-action-menu-item icon="share" x-show="(view === 'files' || view === 'shared') && ! _isSharedContext()" @click="openUnifiedShare(row)">{{ __('files.share') }}</x-action-menu-item>
    {{-- Write actions: hidden for read-only shared-folder members --}}
    <x-action-menu-item icon="pencil" x-show="_canEditActive()" @click="startRename(row)">{{ __('files.rename') }}</x-action-menu-item>
    <x-action-menu-item icon="arrows-right-left" x-show="_canEditActive()" @click="openMove(row)">{{ __('files.move') }}</x-action-menu-item>
    <x-action-menu-item icon="tag" x-show="_canEditActive()" @click="openTags(row)">{{ __('files.edit_tags') }}</x-action-menu-item>
    {{-- OCR indexing and versions: personal context only (not implemented for shared) --}}
    <x-action-menu-item icon="sparkles" x-show="row.kind === 'file' && _textCapable(row) && ! _isSharedContext()" @click="indexFile(row)">{{ __('files.make_searchable') }}</x-action-menu-item>
    <x-action-menu-item icon="arrow-path" x-show="row.kind !== 'folder' && ! _isSharedContext()" @click="openVersions(row)">{{ __('files.versions') }}</x-action-menu-item>
    <x-action-menu-item icon="document-text" x-show="isMarkdown(row) && ! _isSharedContext()" @click="openMigrate(row)">{{ __('files.migrate_to_note') }}</x-action-menu-item>
    <x-action-menu-item icon="trash" danger x-show="_canEditActive()" @click="confirmDelete(row)">{{ __('common.delete') }}</x-action-menu-item>
</x-action-menu>
