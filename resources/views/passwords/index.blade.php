<x-layouts.app :title="__('passwords.title')">
  @php
      $viewBindings = [
          [
              'clipboardClearSeconds' => 20,
              'tfaUrl' => url('/passwords/tfa-directory'),
          ],
          [
              'copied' => __('passwords.copied'),
              'iconsDone' => __('passwords.icons_done'),
              'emptyTrashConfirm' => __('passwords.empty_trash_confirm'),
              'save' => __('passwords.save'),
              'folderName' => __('passwords.folder_name'),
              'deleteFolderConfirm' => __('passwords.delete_folder_confirm'),
              'bulkPurgeConfirm' => __('passwords.bulk_purge_confirm'),
              'deleteConfirm' => __('passwords.delete_confirm'),
              'titleLabel' => __('passwords.title_label'),
              'customLabel' => __('passwords.custom_changed'),
              'saveConflict' => __('passwords.save_conflict'),
              'invalidList' => __('passwords.invalid_list'),
              'saveFailed' => __('passwords.save_failed'),
              'recipientNotFound' => __('passwords.recipient_not_found'),
              'fingerprintChangedWarn' => __('passwords.fingerprint_changed_warn'),
              'inviteSent' => __('passwords.invite_sent'),
              'alreadyMember' => __('passwords.already_member'),
              'inviteInvalid' => __('passwords.invite_invalid'),
              'manageMembers' => __('passwords.manage_members'),
              'members' => __('passwords.members'),
              'memberStatusPending' => __('passwords.member_status_pending'),
              'memberStatusActive' => __('passwords.member_status_active'),
              'removeMember' => __('passwords.remove_member'),
              'removeMemberConfirm' => __('passwords.remove_member_confirm'),
              'rotatingKeys' => __('passwords.rotating_keys'),
              'deleteVault' => __('passwords.delete_vault'),
              'deleteVaultConfirm' => __('passwords.delete_vault_confirm'),
              'memberRemoved' => __('passwords.member_removed'),
              'newSharedVaultName' => __('passwords.new_shared_vault_name'),
              'moveDenied' => __('passwords.move_denied'),
              'passkeyRemoveConfirm' => __('passwords.passkey_remove_confirm'),
              'types' => [
                  'login' => __('passwords.type_login'),
                  'password' => __('passwords.type_password'),
                  'card' => __('passwords.type_card'),
                  'wifi' => __('passwords.type_wifi'),
                  'license' => __('passwords.type_license'),
                  'server' => __('passwords.type_server'),
                  'passkey' => __('passwords.type_passkey'),
                  'identity' => __('passwords.type_identity'),
                  'secure_note' => __('passwords.type_secure_note'),
              ],
              'strengthVeryWeak' => __('passwords.strength_very_weak'),
              'strengthWeak' => __('passwords.strength_weak'),
              'strengthFair' => __('passwords.strength_fair'),
              'strengthGood' => __('passwords.strength_good'),
              'strengthStrong' => __('passwords.strength_strong'),
              'fields' => [
                  'username' => __('passwords.f_username'),
                  'password' => __('passwords.f_password'),
                  'url' => __('passwords.f_url'),
                  'urls' => __('passwords.f_urls'),
                  'totp' => __('passwords.f_totp'),
                  'note' => __('passwords.f_note'),
                  'cardholder' => __('passwords.f_cardholder'),
                  'number' => __('passwords.f_number'),
                  'brand' => __('passwords.f_brand'),
                  'expiry' => __('passwords.f_expiry'),
                  'cvv' => __('passwords.f_cvv'),
                  'pin' => __('passwords.f_pin'),
                  'ssid' => __('passwords.f_ssid'),
                  'security' => __('passwords.f_security'),
                  'hidden' => __('passwords.f_hidden'),
                  'product' => __('passwords.f_product'),
                  'licensekey' => __('passwords.f_licensekey'),
                  'owner' => __('passwords.f_owner'),
                  'email' => __('passwords.f_email'),
                  'host' => __('passwords.f_host'),
                  'port' => __('passwords.f_port'),
                  'rpId' => __('passwords.f_rpId'),
                  'userName' => __('passwords.f_userName'),
                  'userDisplayName' => __('passwords.f_userDisplayName'),
                  'firstName' => __('passwords.f_firstName'),
                  'lastName' => __('passwords.f_lastName'),
                  'phone' => __('passwords.f_phone'),
                  'company' => __('passwords.f_company'),
                  'street' => __('passwords.f_street'),
                  'city' => __('passwords.f_city'),
                  'state' => __('passwords.f_state'),
                  'zip' => __('passwords.f_zip'),
                  'country' => __('passwords.f_country'),
              ],
              'exportTransferEmpty' => __('passwords.export_transfer_empty'),
              'exportTransferLimit' => __('passwords.export_transfer_limit'),
              'exportDone' => __('passwords.export_done'),
              'exportFailed' => __('passwords.export_failed'),
              'resetConfirmWord' => __('passwords.reset_confirm_word'),
              'resetDone' => __('passwords.reset_done'),
              'resetFailed' => __('passwords.reset_failed'),
              'resetPartial' => __('passwords.reset_partial'),
              'defaultVaultName' => __('passwords.default_vault_name'),
          ],
      ];
  @endphp
  <div data-ll-feature="passwords" data-load-error="{{ __('common.page_feature_failed') }}" x-data="passwords($binding[0], $binding[1])" @keydown.window="_hotkey($event)" data-alpine-values="{{ json_encode($viewBindings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}">

    {{-- Zero-knowledge gate: secrets decrypt with the vault key. --}}
    @include('vault._panel', ['serverConfigured' => \App\Models\Vault::current() !== null])

    <x-vault-state />

    <template x-if="state === 'ready'">
      <div>
        <x-page-heading :title="__('passwords.title')">
          <x-slot:actions>
            <div class="flex items-center gap-2">
            <button type="button" @click="refreshAllIcons()" :disabled="iconRefreshing" title="{{ __('passwords.refresh_icons') }}" class="inline-flex min-h-11 items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-100 disabled:opacity-50 dark:text-gray-300 dark:hover:bg-gray-800">
              <span :class="iconRefreshing ? 'animate-spin' : ''"><x-icon name="arrow-path" class="h-4 w-4" /></span>
              <span class="hidden sm:inline" x-text="iconRefreshing ? (iconProgress.done + ' / ' + iconProgress.total) : $binding[0]" data-alpine-values="{{ json_encode([__('passwords.refresh_icons')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
            </button>
            <button type="button" @click="openGen(null)" title="{{ __('passwords.generate') }}" class="inline-flex min-h-11 items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800"><x-icon name="key" class="h-4 w-4" /><span class="hidden sm:inline">{{ __('passwords.generate') }}</span></button>
            <button type="button" @click="openImport()" class="inline-flex min-h-11 items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800"><x-icon name="arrow-up-tray" class="h-4 w-4" />{{ __('passwords.import') }}</button>
            <button type="button" @click="openExport()" class="inline-flex min-h-11 items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800"><x-icon name="arrow-down-tray" class="h-4 w-4" /><span class="hidden sm:inline">{{ __('passwords.export') }}</span></button>
            <div x-show="! isSharedVault(filterFolder) || canEditVault(filterFolder)" class="relative" x-data="{ open: false }" @keydown.escape="open = false">
              <x-button variant="primary" @click="open = ! open"><x-icon name="plus" class="mr-1.5 h-4 w-4" />{{ __('passwords.new') }}</x-button>
              <div x-show="open" x-cloak @click.outside="open = false" class="absolute right-0 z-30 mt-1 w-52 rounded-xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] py-1 shadow-lg">
                <template x-for="t in creatableTypes" :key="t">
                  <button type="button" @click="newItem(t); open = false" class="flex w-full items-center gap-2.5 px-3 py-2 text-left text-sm text-gray-700 dark:text-gray-300 hover:bg-accent/5">
                    <span class="text-gray-400">@include('passwords._icon', ['expr' => 't', 'cls' => 'h-4 w-4'])</span>
                    <span x-text="typeLabel(t)"></span>
                  </button>
                </template>
              </div>
            </div>
            </div>
          </x-slot:actions>
        </x-page-heading>

        <div class="mt-6 flex flex-col divide-y divide-black/[0.06] overflow-hidden rounded-2xl border border-black/[0.06] bg-white shadow-sm shadow-black/5 md:flex-row md:divide-x md:divide-y-0 dark:divide-white/10 dark:border-white/10 dark:bg-[#1c1c1e]" style="min-height: calc(100vh - 15rem);">
          {{-- Left: vaults and tags --}}
          <aside class="w-full shrink-0 md:w-56">
            <div class="p-3">
              {{-- Vaults (Tresore) --}}
              <div class="mb-2">
                <div class="mb-1 flex items-center justify-between px-1">
                  <span class="text-[11px] font-semibold uppercase tracking-wide text-gray-400">{{ __('passwords.folders') }}</span>
                  <button type="button" @click="addFolder()" title="{{ __('passwords.new_folder') }}" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-300"><x-icon name="plus" class="h-4 w-4" /></button>
                </div>
                <button type="button" @click="filterFolder = ''; view = 'list'" :class="filterFolder === '' && view === 'list' ? 'bg-accent/10 text-accent' : 'text-gray-600 dark:text-gray-400 hover:bg-accent/5'" class="flex w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-xs">
                  <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg text-white shadow-sm" style="background:#7066f5"><x-icon name="squares-2x2" class="h-4 w-4" /></span><span class="truncate">{{ __('passwords.all_vaults') }}</span>
                </button>
                <template x-for="f in folders" :key="f.id">
                  <div class="group flex items-center gap-1 rounded-md pr-1"
                       :class="(filterFolder === f.id && view === 'list') ? 'bg-accent/10 text-accent' : (_dragOver === f.id ? 'ring-1 ring-inset ring-gray-400' : 'hover:bg-accent/5')"
                       @dragover.prevent="_dragOver = f.id"
                       @dragleave="_dragOver = null"
                       @drop.prevent="_dragOver = null; moveItems(_dragId ? [_dragId] : selectedIds, f.id)">
                    <button type="button" @click="filterFolder = filterFolder === f.id ? '' : f.id; view = 'list'" class="flex min-w-0 flex-1 items-center gap-2.5 rounded-lg px-2 py-1.5 text-left text-xs" :class="filterFolder === f.id && view === 'list' ? 'text-accent' : 'text-gray-600 dark:text-gray-400'">
                      <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg text-white shadow-sm" style="background:#3b9fd6"><x-icon name="archive-box" class="h-4 w-4" /></span><span class="truncate" x-text="f.name"></span>
                    </button>
                    <button type="button" x-show="canManageVault(f.id)" @click="renameFolder(f)" class="shrink-0 text-gray-400 md:opacity-0 hover:text-gray-600 md:group-hover:opacity-100"><x-icon name="pencil" class="h-3 w-3" /></button>
                    <button type="button" x-show="canManageVault(f.id) && folders.length > 1" @click="deleteFolder(f)" class="shrink-0 text-gray-400 md:opacity-0 hover:text-red-600 md:group-hover:opacity-100"><x-icon name="trash" class="h-3 w-3" /></button>
                  </div>
                </template>
              </div>
              {{-- Shared vaults --}}
              <div class="mt-2 border-t border-gray-100 dark:border-gray-800 pt-2">
                <div class="mb-1 flex items-center justify-between px-1">
                  <span class="text-[11px] font-semibold uppercase tracking-wide text-gray-400">{{ __('passwords.shared_vaults') }}</span>
                  <button type="button" @click="createSharedVault()" title="{{ __('passwords.new_shared_vault') }}" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-300"><x-icon name="plus" class="h-4 w-4" /></button>
                </div>
                <template x-for="sv in sharedVaults" :key="sv.id">
                  <div class="group flex items-center gap-1 rounded-md pr-1"
                       :class="(filterFolder === sv.id && view === 'list') ? 'bg-accent/10 text-accent' : (_dragOver === sv.id ? 'ring-1 ring-inset ring-gray-400' : 'hover:bg-accent/5')"
                       @dragover="canEditVault(sv.id) ? ($event.preventDefault(), _dragOver = sv.id) : null"
                       @dragleave="_dragOver = null"
                       @drop.prevent="_dragOver = null; if (canEditVault(sv.id)) moveItems(_dragId ? [_dragId] : selectedIds, sv.id)">
                    <button
                      type="button"
                      @click="filterFolder = filterFolder === sv.id ? '' : sv.id; view = 'list'"
                      class="flex min-w-0 flex-1 items-center gap-2.5 rounded-lg px-2 py-1.5 text-left text-xs"
                      :class="filterFolder === sv.id && view === 'list' ? 'text-accent' : 'text-gray-600 dark:text-gray-400'"
                    >
                      <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg text-white shadow-sm" style="background:#59ad6b"><x-icon name="users" class="h-4 w-4" /></span>
                      <span class="min-w-0 flex-1">
                        <span class="block truncate" x-text="sv.name"></span>
                        <span class="block text-[10px] text-gray-400" x-text="sv.role === 'read' ? $binding[0] : (sv.role === 'edit' ? $binding[1] : $binding[2])" data-alpine-values="{{ json_encode([__('passwords.role_read'), __('passwords.role_edit'), __('passwords.role_manage')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
                      </span>
                    </button>
                    <button type="button" x-show="sv.role === 'manage'" @click="openShareDialog(sv.id)" title="{{ __('passwords.share_vault') }}" class="shrink-0 text-gray-400 md:opacity-0 hover:text-gray-600 md:group-hover:opacity-100"><x-icon name="user-plus" class="h-3 w-3" /></button>
                    <button type="button" x-show="sv.role === 'manage'" @click="openManageMembers(sv.id)" title="{{ __('passwords.manage_members') }}" class="shrink-0 text-gray-400 md:opacity-0 hover:text-gray-600 md:group-hover:opacity-100"><x-icon name="users" class="h-3 w-3" /></button>
                    <button type="button" x-show="sv.role === 'manage'" @click="deleteSharedVault(sv.id)" title="{{ __('passwords.delete_vault') }}" class="shrink-0 text-gray-400 md:opacity-0 hover:text-red-600 md:group-hover:opacity-100"><x-icon name="trash" class="h-3 w-3" /></button>
                  </div>
                </template>
                <p x-show="! sharedVaults.length" x-cloak class="px-2.5 py-1.5 text-xs text-gray-400">{{ __('passwords.no_shared_yet') }}</p>
              </div>
              {{-- Pending invitations --}}
              <template x-if="pendingInvites.length > 0">
                <div class="mt-2 border-t border-gray-100 dark:border-gray-800 pt-2">
                  <span class="mb-1 block px-1 text-[11px] font-semibold uppercase tracking-wide text-amber-500">{{ __('passwords.pending_invites') }}</span>
                  <template x-for="inv in pendingInvites" :key="inv.member_id">
                    <div class="flex items-center gap-1 rounded-md px-2.5 py-1.5">
                      <x-icon name="envelope-open" class="h-3.5 w-3.5 shrink-0 text-amber-400" />
                      <span class="min-w-0 flex-1 truncate text-xs text-gray-600 dark:text-gray-400" x-text="inv.vault_id"></span>
                      <button type="button" @click="acceptInvite(inv)" class="shrink-0 rounded-md px-2 py-0.5 text-[11px] font-medium bg-amber-100 dark:bg-amber-900/40 text-amber-700 dark:text-amber-300 hover:bg-amber-200 dark:hover:bg-amber-800/40">{{ __('passwords.accept') }}</button>
                    </div>
                  </template>
                </div>
              </template>
              {{-- Tags --}}
              <div x-show="allTags.length" x-cloak class="mb-2 border-t border-gray-100 dark:border-gray-800 pt-2">
                <span class="mb-1 block px-1 text-[11px] font-semibold uppercase tracking-wide text-gray-400">{{ __('passwords.tags') }}</span>
                <div class="flex flex-wrap gap-1">
                  <template x-for="t in allTags" :key="'t' + t">
                    <button type="button" @click="filterTag = filterTag === t ? '' : t" :class="filterTag === t ? 'll-accent' : 'bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-400 hover:bg-accent/5'" class="rounded-full px-2 py-0.5 text-[11px]" x-text="'#' + t"></button>
                  </template>
                </div>
              </div>
              {{-- Health + Trash --}}
              <div class="border-t border-gray-100 dark:border-gray-800 pt-2">
                <button type="button" @click="view = view === 'health' ? 'list' : 'health'; draft = null" class="flex w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-xs" :class="view === 'health' ? 'bg-accent/10 text-accent' : 'text-gray-600 dark:text-gray-400 hover:bg-accent/5'">
                  <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg text-white shadow-sm" style="background:#d9a441"><x-icon name="shield-check" class="h-4 w-4" /></span><span class="flex-1 text-left">{{ __('passwords.health') }}</span>
                  <span x-show="healthCount" x-text="healthCount" class="rounded-full bg-amber-100 dark:bg-amber-900/40 px-1.5 text-[11px] font-medium text-amber-700 dark:text-amber-300"></span>
                </button>
                <button type="button" @click="view = view === 'trash' ? 'list' : 'trash'; current = null; draft = null" class="flex w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-xs" :class="view === 'trash' ? 'bg-accent/10 text-accent' : 'text-gray-600 dark:text-gray-400 hover:bg-accent/5'">
                  <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg text-white shadow-sm" style="background:#6b7280"><x-icon name="trash" class="h-4 w-4" /></span><span class="flex-1 text-left">{{ __('passwords.trash') }}</span>
                  <span x-show="trashCount" x-text="trashCount" class="text-gray-400"></span>
                </button>
              </div>
            </div>
          </aside>

          {{-- Middle: the item list --}}
          <div class="w-full shrink-0 md:w-80">
            <div class="p-3">
              <div class="mb-2 flex items-center gap-2">
                <div class="relative min-w-0 flex-1">
                  <x-search-field x-model="query" :placeholder="__('passwords.search')" class="w-full" />
                </div>
                <select x-show="view === 'list'" x-model="filterType" title="{{ __('passwords.filter_type') }}" class="shrink-0 rounded-lg border-gray-200 bg-gray-50 py-2 pl-2 pr-7 text-sm focus:border-accent focus:ring-accent dark:border-gray-700 dark:bg-gray-800">
                  <option value="">{{ __('passwords.all') }}</option>
                  <template x-for="t in typeList()" :key="'ft' + t"><option :value="t" x-text="typeLabel(t)"></option></template>
                </select>
              </div>
              <div x-show="view === 'health'" x-cloak class="mb-2 flex items-center justify-between gap-2 rounded-lg bg-gray-50 dark:bg-gray-800/60 px-3 py-2">
                <span class="text-xs text-gray-500 dark:text-gray-400" x-text="healthCount ? (healthCount + ' ' + $binding[0] + '') : $binding[1]" data-alpine-values="{{ json_encode([__('passwords.health_issues'), __('passwords.health_ok')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
                <input type="file" hidden x-ref="breachList" @change="checkBreaches($event.target.files[0]); $event.target.value = ''">
                <x-button variant="primary" size="sm" @click="$refs.breachList.click()" ::disabled="breachChecking" class="shrink-0" x-text="breachChecking ? $binding[0] : $binding[1]"  data-alpine-values="{{ json_encode([__('passwords.checking'), __('passwords.check_breaches')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"/>
              </div>
              {{-- Trash view header: count + empty-trash --}}
              <div x-show="view === 'trash'" x-cloak class="mb-2 flex items-center justify-between gap-2 rounded-lg bg-gray-50 dark:bg-gray-800/60 px-3 py-2">
                <span class="text-xs text-gray-500 dark:text-gray-400"><span x-text="trashCount"></span> {{ __('passwords.trash') }}</span>
                <x-button variant="danger" size="sm" icon="trash" class="shrink-0" x-show="trashCount" @click="emptyTrash()">{{ __('passwords.empty_trash') }}</x-button>
              </div>
              {{-- Read-only notice for shared vaults --}}
              <x-alert variant="info" x-show="isSharedVault(filterFolder) && sharedVaultRole(filterFolder) === 'read'" x-cloak class="mb-2 flex items-center gap-2 text-xs">
                <x-icon name="information-circle" class="h-4 w-4 shrink-0" />
                <span>{{ __('passwords.read_only_notice') }}</span>
              </x-alert>
              {{-- Bulk-select toolbar --}}
              <div x-show="selectedIds.length && (! isSharedVault(filterFolder) || canEditVault(filterFolder))" x-cloak class="mb-2 rounded-lg ll-accent text-white">
                <div class="flex items-center justify-between gap-2 px-3 py-2">
                  <span class="text-xs font-medium" x-text="selectedIds.length + ' ' + $binding[0] + ''" data-alpine-values="{{ json_encode([__('passwords.selected')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
                  <div class="flex items-center gap-0.5">
                    <button type="button" @click="toggleSelectAll()" title="{{ __('passwords.select_all') }}" class="rounded-md p-1.5 hover:bg-white/15 dark:hover:bg-black/10"><x-icon name="check-circle" class="h-4 w-4" /></button>
                    <button type="button" x-show="! isSharedVault(filterFolder)" @click="bulkDelete()" title="{{ __('passwords.delete') }}" class="rounded-md p-1.5 hover:bg-white/15 dark:hover:bg-black/10"><x-icon name="trash" class="h-4 w-4" /></button>
                    <button type="button" @click="clearSelection()" title="{{ __('passwords.cancel') }}" class="rounded-md p-1.5 hover:bg-white/15 dark:hover:bg-black/10"><x-icon name="x-mark" class="h-4 w-4" /></button>
                  </div>
                </div>
                {{-- Move-to submenu --}}
                <div class="border-t border-white/20 dark:border-gray-900/20 px-3 py-2" x-data="{ moveOpen: false }" @click.outside="moveOpen = false">
                  <button type="button" @click="moveOpen = ! moveOpen" class="flex w-full items-center gap-1.5 text-xs font-medium opacity-80 hover:opacity-100">
                    <x-icon name="arrows-right-left" class="h-3.5 w-3.5" />
                    <span>{{ __('passwords.move_to') }}</span>
                    <x-icon name="chevron-down" class="h-3 w-3 ml-auto" />
                  </button>
                  <div x-show="moveOpen" x-cloak class="mt-1 space-y-0.5">
                    <template x-for="f in folders" :key="'mv' + f.id">
                      <button type="button"
                              x-show="f.id !== filterFolder"
                              @click="moveItems(selectedIds, f.id); moveOpen = false"
                              class="flex w-full items-center gap-2 rounded px-2 py-1 text-left text-xs text-white/80 dark:text-gray-900/80 hover:bg-white/15 dark:hover:bg-black/10">
                        <x-icon name="archive-box" class="h-3 w-3" />
                        <span x-text="f.name"></span>
                      </button>
                    </template>
                    <template x-for="sv in sharedVaults" :key="'mv' + sv.id">
                      <button type="button"
                              x-show="sv.id !== filterFolder && canEditVault(sv.id)"
                              @click="moveItems(selectedIds, sv.id); moveOpen = false"
                              class="flex w-full items-center gap-2 rounded px-2 py-1 text-left text-xs text-white/80 dark:text-gray-900/80 hover:bg-white/15 dark:hover:bg-black/10">
                        <x-icon name="users" class="h-3 w-3" />
                        <span x-text="sv.name"></span>
                      </button>
                    </template>
                  </div>
                </div>
              </div>
              <div class="max-h-[70vh] overflow-y-auto">
                <template x-if="! filtered.length"><x-list-empty filtered="query.trim() || filterType || filterFolder || filterTag" :message="__('passwords.empty')" class="px-4 py-8" /></template>
                <template x-for="x in filtered" :key="x.id">
                  <div class="group flex items-center gap-1.5 rounded-lg pl-1.5 pr-2" :class="(isSelected(x.id) || (current && current.id === x.id)) ? 'bg-accent/10 text-accent' : 'hover:bg-accent/5'"
                       draggable="true"
                       @dragstart="_dragId = selectedIds.includes(x.id) ? null : x.id"
                       @dragend="_dragId = null; _dragOver = null">
                    <input type="checkbox" x-show="! isSharedVault(filterFolder)" :checked="isSelected(x.id)" @change="toggleSelect(x.id)" @click.stop class="h-4 w-4 shrink-0 rounded border-gray-300 text-gray-900 focus:ring-0 dark:border-gray-600 dark:bg-gray-700" :class="(selectedIds.length || isSelected(x.id)) ? '' : 'opacity-0 group-hover:opacity-100'">
                    <button type="button" @click="openItem(x)" class="flex min-w-0 flex-1 items-center gap-2.5 py-2 text-left">
                      <span class="flex h-8 w-8 shrink-0 items-center justify-center overflow-hidden rounded-lg"
                            :class="x.type === 'login' ? ((! iconSrc(x)) ? 'text-xs font-semibold text-white' : 'bg-gray-100 dark:bg-gray-800 text-gray-500') : 'text-white shadow-sm'"
                            :style="x.type === 'login' ? ((! iconSrc(x)) ? ('background:' + avatarColor(x)) : '') : ('background:' + typeTint(x.type))">
                        <template x-if="x.type === 'login' && iconSrc(x)"><img :src="iconSrc(x)" alt="" class="h-full w-full object-contain"></template>
                        <template x-if="x.type === 'login' && ! iconSrc(x)"><span x-text="avatarText(x)"></span></template>
                        <template x-if="x.type !== 'login'"><span>@include('passwords._icon', ['expr' => 'x.type', 'cls' => 'h-4 w-4'])</span></template>
                      </span>
                      <span class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-medium text-gray-900 dark:text-gray-100" x-text="x.title"></span>
                        <span class="block truncate text-xs text-gray-400" x-text="x.type === 'card' ? (cardBrand(x.fields.number) || typeLabel('card')) : (x.fields.username || (x.fields.urls && x.fields.urls[0]) || x.fields.ssid || x.fields.host || x.fields.product || x.fields.email || x.fields.firstName || typeLabel(x.type))"></span>
                        <span x-show="view === 'health'" x-cloak class="mt-1 flex flex-wrap gap-1">
                          <template x-if="issuesFor(x) && issuesFor(x).breach > 0"><span class="rounded bg-red-100 dark:bg-red-900/40 px-1.5 py-0.5 text-[10px] font-medium text-red-700 dark:text-red-300">{{ __('passwords.issue_breached') }}</span></template>
                          <template x-if="issuesFor(x) && issuesFor(x).reused"><span class="rounded bg-amber-100 dark:bg-amber-900/40 px-1.5 py-0.5 text-[10px] font-medium text-amber-700 dark:text-amber-300">{{ __('passwords.issue_reused') }}</span></template>
                          <template x-if="issuesFor(x) && issuesFor(x).weak"><span class="rounded bg-gray-100 dark:bg-gray-800 px-1.5 py-0.5 text-[10px] font-medium text-gray-600 dark:text-gray-400">{{ __('passwords.issue_weak') }}</span></template>
                          <template x-if="issuesFor(x) && issuesFor(x).no2fa"><span class="rounded bg-blue-100 dark:bg-blue-900/40 px-1.5 py-0.5 text-[10px] font-medium text-blue-700 dark:text-blue-300">{{ __('passwords.issue_no2fa') }}</span></template>
                          <template x-if="issuesFor(x) && issuesFor(x).expiring"><span class="rounded bg-orange-100 dark:bg-orange-900/40 px-1.5 py-0.5 text-[10px] font-medium text-orange-700 dark:text-orange-300">{{ __('passwords.issue_expiring') }}</span></template>
                        </span>
                      </span>
                      <span x-show="x.favorite" class="shrink-0 text-amber-500"><x-icon name="star-solid" class="h-3.5 w-3.5" /></span>
                    </button>
                  </div>
                </template>
              </div>
            </div>
          </div>

          {{-- Right: detail or edit --}}
          <section class="min-w-0 flex-1">
            {{-- EDIT / NEW --}}
            <template x-if="draft">
              <div class="p-6">
                <div class="mb-4 flex items-center gap-3">
                  <span class="flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-lg"
                        :class="draft.type === 'login' ? ((! iconSrc(draft)) ? 'text-sm font-semibold text-white' : 'bg-gray-100 dark:bg-gray-800 text-gray-500') : 'text-white shadow-sm'"
                        :style="draft.type === 'login' ? ((! iconSrc(draft)) ? ('background:' + avatarColor(draft)) : '') : ('background:' + typeTint(draft.type))">
                    <template x-if="draft.type === 'login' && iconSrc(draft)"><img :src="iconSrc(draft)" alt="" class="h-full w-full object-contain"></template>
                    <template x-if="draft.type === 'login' && ! iconSrc(draft)"><span x-text="avatarText(draft)"></span></template>
                    <template x-if="draft.type !== 'login'"><span>@include('passwords._icon', ['expr' => 'draft.type', 'cls' => 'h-5 w-5'])</span></template>
                  </span>
                  <input type="text" x-model="draft.title" placeholder="{{ __('passwords.title_placeholder') }}" class="flex-1 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-base font-medium focus:border-accent focus:ring-accent">
                </div>
                <div class="space-y-3">
                  <template x-for="[k, ft] in fieldsOf(draft.type)" :key="k">
                    <div>
                      <label class="block text-xs font-medium text-gray-500 dark:text-gray-400" x-text="fieldLabel(k)"></label>
                      {{-- text --}}
                      <template x-if="ft === 'text'"><input type="text" x-model="draft.fields[k]" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent"></template>
                      {{-- textarea --}}
                      <template x-if="ft === 'textarea'"><textarea x-model="draft.fields[k]" rows="3" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent"></textarea></template>
                      {{-- select (security) --}}
                      <template x-if="ft === 'select'"><select x-model="draft.fields[k]" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent"><template x-for="o in securityOptions" :key="o"><option :value="o" x-text="o"></option></template></select></template>
                      {{-- checkbox (hidden) --}}
                      <template x-if="ft === 'checkbox'"><label class="mt-1 flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" x-model="draft.fields[k]" class="rounded border-gray-300 dark:border-gray-600 text-gray-900 focus:ring-0"> <span x-text="fieldLabel(k)"></span></label></template>
                      {{-- password/secret --}}
                      <template x-if="ft === 'password'">
                        <div class="mt-1">
                          <div class="flex items-center gap-1.5">
                            <input :type="reveal[k] ? 'text' : 'password'" x-model="draft.fields[k]" @input="k === 'password' && _updateStrength($event.target.value)" class="block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 font-mono text-sm focus:border-accent focus:ring-accent">
                            <button type="button" @click="toggleReveal(k)" :aria-label="reveal[k] ? $binding[0] : $binding[1]" class="shrink-0 rounded-md p-2 text-gray-500 hover:bg-accent/5" data-alpine-values="{{ json_encode([__('passwords.hide'), __('passwords.reveal')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"><x-icon x-show="!reveal[k]" name="eye" class="h-4 w-4" /><x-icon x-show="reveal[k]" name="eye-slash" class="h-4 w-4" /></button>
                            <button type="button" x-show="k === 'password'" @click="openGen(k)" title="{{ __('passwords.generate') }}" class="shrink-0 rounded-md p-2 text-gray-500 hover:bg-accent/5"><x-icon name="arrow-path" class="h-4 w-4" /></button>
                          </div>
                          {{-- Strength bar (edit form, password field only) --}}
                          <div x-show="k === 'password' && strengthScore !== null" class="mt-1.5">
                            <div class="flex items-center gap-2">
                              <div class="flex flex-1 gap-0.5">
                                <template x-for="si in [0,1,2,3,4]" :key="si">
                                  <div class="h-1.5 flex-1 rounded-full transition-colors"
                                       :class="strengthScore >= si ? (['bg-red-500','bg-orange-500','bg-yellow-500','bg-lime-500','bg-green-500'][strengthScore]) : 'bg-gray-200 dark:bg-gray-700'"></div>
                                </template>
                              </div>
                              <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400" x-text="strengthLabel"></span>
                            </div>
                            <div x-show="crackTime" class="mt-0.5 text-xs text-gray-400">{{ __('passwords.crack_time') }}: <span x-text="crackTime"></span></div>
                          </div>
                        </div>
                      </template>
                      {{-- multi-url (login) --}}
                      <template x-if="ft === 'urls'">
                        <div class="mt-1 space-y-1.5">
                          <template x-for="(u, i) in (draft?.fields?.urls || [])" :key="i">
                            <div class="flex items-center gap-1.5">
                              <input type="text" x-model="draft.fields.urls[i]" placeholder="https://…" class="block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent">
                              <button type="button" @click="removeUrl(i)" class="shrink-0 rounded-md p-2 text-gray-400 hover:bg-accent/5"><x-icon name="x-mark" class="h-4 w-4" /></button>
                            </div>
                          </template>
                          <button type="button" @click="addUrl()" class="text-xs font-medium text-gray-500 hover:text-gray-800 dark:hover:text-gray-200">+ {{ __('passwords.add_url') }}</button>
                        </div>
                      </template>
                      {{-- live card-brand hint --}}
                      <p x-show="draft.type === 'card' && k === 'number' && cardBrand(draft.fields.number)" x-cloak class="mt-1 text-xs text-gray-500 dark:text-gray-400" x-text="cardBrand(draft.fields.number)"></p>
                    </div>
                  </template>

                  {{-- Folder --}}
                  <div>
                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('passwords.folder') }}</label>
                    <select x-model="draft.folder" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent">
                      <template x-for="f in folders" :key="f.id"><option :value="f.id" x-text="f.name"></option></template>
                    </select>
                  </div>
                  {{-- Tags --}}
                  <div>
                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('passwords.tags') }}</label>
                    <x-tag-field :placeholder="__('passwords.tags_placeholder')" />
                  </div>
                  {{-- Custom fields --}}
                  <div>
                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('passwords.custom_fields') }}</label>
                    <div class="mt-1 space-y-2">
                      <template x-for="(c, i) in (draft?.custom || [])" :key="i">
                        <div class="space-y-1.5 rounded-md border border-gray-200 dark:border-gray-800 p-2">
                          <div class="flex items-center gap-1.5">
                            <input type="text" x-model="c.label" placeholder="{{ __('passwords.custom_label') }}" class="min-w-0 flex-1 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent">
                            <select x-model="c.kind" class="shrink-0 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-xs focus:border-accent focus:ring-accent">
                              <option value="text">{{ __('passwords.kind_text') }}</option>
                              <option value="secret">{{ __('passwords.kind_secret') }}</option>
                              <option value="multiline">{{ __('passwords.kind_multiline') }}</option>
                              <option value="url">{{ __('passwords.kind_url') }}</option>
                            </select>
                            <button type="button" @click="removeCustom(i)" class="shrink-0 rounded-md p-2 text-gray-400 hover:bg-accent/5"><x-icon name="x-mark" class="h-4 w-4" /></button>
                          </div>
                          <template x-if="c.kind === 'multiline'"><textarea x-model="c.value" rows="2" placeholder="{{ __('passwords.custom_value') }}" class="block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent"></textarea></template>
                          <template x-if="c.kind !== 'multiline'">
                            <div class="flex items-center gap-1.5">
                              <input :type="c.kind === 'secret' && ! reveal['c' + i] ? 'password' : 'text'" x-model="c.value" placeholder="{{ __('passwords.custom_value') }}" class="block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent" :class="c.kind === 'secret' ? 'font-mono' : ''">
                              <button type="button" x-show="c.kind === 'secret'" @click="toggleReveal('c' + i)" :aria-label="reveal['c' + i] ? $binding[0] : $binding[1]" class="shrink-0 rounded-md p-2 text-gray-500 hover:bg-accent/5" data-alpine-values="{{ json_encode([__('passwords.hide'), __('passwords.reveal')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"><x-icon x-show="!reveal['c' + i]" name="eye" class="h-4 w-4" /><x-icon x-show="reveal['c' + i]" name="eye-slash" class="h-4 w-4" /></button>
                            </div>
                          </template>
                        </div>
                      </template>
                      <button type="button" @click="addCustom()" class="text-xs font-medium text-gray-500 hover:text-gray-800 dark:hover:text-gray-200">+ {{ __('passwords.add_field') }}</button>
                    </div>
                  </div>
                  <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" x-model="draft.favorite" class="rounded border-gray-300 dark:border-gray-600 text-gray-900 focus:ring-0">{{ __('passwords.favorite') }}</label>
                </div>

                {{-- Version history with what changed (edit of an existing item) --}}
                <div x-show="draft?.id && current && versionChanges(current).length" x-cloak class="mt-4 border-t border-gray-100 dark:border-gray-800 pt-3">
                  <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-400">{{ __('passwords.versions_heading') }}</p>
                  <ul class="max-h-40 space-y-1.5 overflow-y-auto">
                    <template x-for="(vc, i) in (current ? versionChanges(current) : [])" :key="i">
                      <li class="flex items-center justify-between gap-3 text-xs">
                        <span class="min-w-0 truncate text-gray-600 dark:text-gray-300" x-text="vc.changed.length ? vc.changed.join(', ') : $binding[0]" data-alpine-values="{{ json_encode([__('passwords.no_change')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
                        <span class="shrink-0 tabular-nums text-gray-400" x-text="fmtDate(vc.at)"></span>
                      </li>
                    </template>
                  </ul>
                </div>
                <div class="mt-5 flex justify-end gap-2">
                  <button type="button" @click="cancelEdit()" class="rounded-md px-4 py-2 text-sm font-medium text-gray-500 hover:bg-accent/5">{{ __('passwords.cancel') }}</button>
                  <x-button variant="primary" @click="save()">{{ __('passwords.save') }}</x-button>
                </div>
              </div>
            </template>

            {{-- DETAIL (read-only) --}}
            <template x-if="! draft && current">
              <div class="p-6">
                <div class="mb-4 flex items-start gap-3">
                  <span class="flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-lg"
                        :class="current.type === 'login' ? ((! iconSrc(current)) ? 'text-sm font-semibold text-white' : 'bg-gray-100 dark:bg-gray-800 text-gray-500') : 'text-white shadow-sm'"
                        :style="current.type === 'login' ? ((! iconSrc(current)) ? ('background:' + avatarColor(current)) : '') : ('background:' + typeTint(current.type))">
                    <template x-if="current.type === 'login' && iconSrc(current)"><img :src="iconSrc(current)" alt="" class="h-full w-full object-contain"></template>
                    <template x-if="current.type === 'login' && ! iconSrc(current)"><span x-text="avatarText(current)"></span></template>
                    <template x-if="current.type !== 'login'"><span>@include('passwords._icon', ['expr' => 'current.type', 'cls' => 'h-5 w-5'])</span></template>
                  </span>
                  <div class="min-w-0 flex-1">
                    <h2 class="truncate text-lg font-semibold text-gray-900 dark:text-gray-100" x-text="current.title"></h2>
                    <p class="text-xs text-gray-400" x-text="typeLabel(current.type) + (current.type === 'card' && cardBrand(current.fields.number) ? ' · ' + cardBrand(current.fields.number) : '') + ' · ' + $binding[0] + ' ' + fmtDate(current.updated || current.created)" data-alpine-values="{{ json_encode([__('passwords.updated')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></p>
                    <div x-show="(current.tags || []).length" x-cloak class="mt-1 flex flex-wrap gap-1">
                      <template x-for="t in (current.tags || [])" :key="t"><span class="rounded-full bg-gray-100 dark:bg-gray-800 px-2 py-0.5 text-[11px] text-gray-600 dark:text-gray-400" x-text="'#' + t"></span></template>
                    </div>
                  </div>
                  <div class="flex shrink-0 items-center gap-1">
                    <button type="button" x-show="canEditCurrent()" @click="toggleFavorite(current)" :class="current.favorite ? 'text-amber-500' : 'text-gray-400'" class="rounded-lg p-2 hover:bg-accent/5"><x-icon x-show="current.favorite" name="star-solid" class="h-4 w-4" /><x-icon x-show="!current.favorite" name="star" class="h-4 w-4" /></button>
                    <x-action-menu :aria-label="__('common.actions')" x-show="canEditCurrent()">
                      <x-action-menu-item icon="pencil" x-show="canEditCurrent()" @click="editCurrent()">{{ __('passwords.edit') }}</x-action-menu-item>
                      <x-action-menu-item icon="arrow-uturn-left" x-show="canEditCurrent() && view === 'trash'" @click="restore(current)">{{ __('passwords.restore') }}</x-action-menu-item>
                      <x-action-menu-item icon="trash" danger x-show="canEditCurrent() && view !== 'trash'" @click="trash(current)">{{ __('passwords.delete') }}</x-action-menu-item>
                    </x-action-menu>
                  </div>
                </div>

                {{-- Password-health warning --}}
                <x-alert variant="warning" x-show="hasIssue(current)" x-cloak class="mb-3 flex items-start gap-2">
                  <x-icon name="exclamation-triangle" class="mt-0.5 h-4 w-4 shrink-0" />
                  <div class="min-w-0 flex-1 space-y-0.5">
                    <p x-show="issuesFor(current) && issuesFor(current).breach > 0" x-text="$binding[0].replace('{n}', String((issuesFor(current) && issuesFor(current).breach) || 0))" data-alpine-values="{{ json_encode([__('passwords.breach_warn', ['count' => '{n}'])], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></p>
                    <div x-show="issuesFor(current) && issuesFor(current).reused">
                      <p>{{ __('passwords.reused_warn') }}</p>
                      <div class="mt-1.5 flex flex-wrap gap-1">
                        <span class="text-xs text-amber-700/80 dark:text-amber-300/80">{{ __('passwords.reused_where') }}</span>
                        <template x-for="y in reusedWith(current)" :key="y.id">
                          <button type="button" @click="openItem(y)" class="rounded bg-amber-100 dark:bg-amber-900/40 px-1.5 py-0.5 text-xs font-medium hover:underline" x-text="y.title"></button>
                        </template>
                      </div>
                    </div>
                    <div x-show="strengthScore !== null && strengthScore <= 2">
                      <p>{{ __('passwords.weak_warn') }}</p>
                      <div x-show="strengthScore !== null && strengthScore <= 2" class="mt-1.5">
                        <div class="flex items-center gap-2">
                          <div class="flex flex-1 gap-0.5">
                            <template x-for="wi in [0,1,2,3,4]" :key="wi">
                              <div class="h-1.5 flex-1 rounded-full transition-colors"
                                   :class="strengthScore >= wi ? (['bg-red-400','bg-orange-400','bg-yellow-400','bg-lime-400','bg-green-400'][strengthScore]) : 'bg-amber-200 dark:bg-amber-900/40'"></div>
                            </template>
                          </div>
                          <span class="shrink-0 text-xs" x-text="strengthLabel"></span>
                        </div>
                        <div x-show="crackTime" class="mt-0.5 text-xs opacity-75">{{ __('passwords.crack_time') }}: <span x-text="crackTime"></span></div>
                      </div>
                    </div>
                    <p x-show="issuesFor(current) && issuesFor(current).expiring">{{ __('passwords.card_expiring_warn') }}</p>
                    <button type="button" x-show="issuesFor(current) && issuesFor(current).breach === null" @click="$refs.breachList.click()" :disabled="breachChecking" class="text-xs font-medium underline disabled:opacity-50" x-text="breachChecking ? $binding[0] : $binding[1]" data-alpine-values="{{ json_encode([__('passwords.checking'), __('passwords.check_breaches')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></button>
                  </div>
                </x-alert>

                {{-- 2FA-available hint (from 2fa.directory), 1Password-style --}}
                <x-alert variant="info" x-show="tfaReady && supports2fa(current)" x-cloak class="mb-3 flex items-start gap-2">
                  <x-icon name="shield-check" class="mt-0.5 h-4 w-4 shrink-0" />
                  <div class="min-w-0 flex-1">
                    <p>{{ __('passwords.tfa_available') }}</p>
                    <div class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1">
                      <button type="button" x-show="canEditCurrent()" @click="editCurrent()" class="text-xs font-medium underline">{{ __('passwords.tfa_add') }}</button>
                      <a x-show="tfaDoc(current)" x-cloak :href="tfaDoc(current)" target="_blank" rel="noopener noreferrer" class="text-xs font-medium underline">{{ __('passwords.tfa_how') }}</a>
                    </div>
                  </div>
                </x-alert>

                {{-- TOTP (login) --}}
                <div x-show="hasTotp(current)" x-cloak class="mb-3 flex items-center justify-between gap-3 rounded-lg bg-gray-50 dark:bg-gray-800/60 px-4 py-3">
                  <div>
                    <p class="text-xs uppercase tracking-wide text-gray-400">{{ __('passwords.f_totp') }}</p>
                    <p class="font-mono text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100" x-text="totpCode(current)"></p>
                  </div>
                  <div class="flex items-center gap-3">
                    <span class="text-sm tabular-nums text-gray-400" x-text="totpRemain(current) + 's'"></span>
                    <button type="button" @click="copy((totpNow[current.id]||{}).code)" class="rounded-md p-2 text-gray-500 hover:bg-gray-200 dark:hover:bg-gray-700"><x-icon name="clipboard" class="h-4 w-4" /></button>
                  </div>
                </div>

                {{-- Wi-Fi QR --}}
                <div x-show="current.type === 'wifi' && wifiQr" x-cloak class="mb-3 flex flex-col items-center rounded-lg border border-gray-100 dark:border-gray-800 p-4">
                  <img :src="wifiQr" alt="" class="h-44 w-44 rounded bg-white p-1">
                  <p class="mt-2 text-xs text-gray-400">{{ __('passwords.wifi_scan') }}</p>
                </div>

                {{-- Attached passkeys (login items only) — privateKey/publicKey are never rendered --}}
                <div x-show="current.type === 'login' && (current.fields?.passkeys || []).length" x-cloak class="mb-3">
                  <dl class="divide-y divide-gray-100 overflow-hidden rounded-xl border border-gray-200 dark:divide-gray-800 dark:border-gray-800">
                    <template x-for="(pk, pkIdx) in (current.fields?.passkeys || [])" :key="pkIdx">
                      <div class="px-4 py-2.5">
                        <dt class="flex items-center gap-1.5 text-xs font-semibold text-blue-600 dark:text-blue-400">
                          <x-icon name="finger-print" class="h-3.5 w-3.5 shrink-0" />
                          <span>{{ __('passwords.passkey_attached') }}</span>
                          <span class="ml-auto inline-flex items-center rounded-full bg-gray-100 dark:bg-gray-800 px-1.5 py-0.5 text-[10px] font-medium text-gray-500 dark:text-gray-400">ES-256</span>
                        </dt>
                        <dd class="mt-1.5 space-y-0.5 text-sm text-gray-900 dark:text-gray-100">
                          <p class="break-all" x-text="pk.rpId"></p>
                          <p class="text-xs text-gray-500 dark:text-gray-400" x-text="pk.userName"></p>
                          <p x-show="pk.createdAt" class="text-xs text-gray-400" x-text="pk.createdAt ? fmtDate(pk.createdAt) : ''"></p>
                        </dd>
                        <div x-show="canEditCurrent()" class="mt-2">
                          <button type="button" @click="removePasskey(pkIdx)" class="text-xs font-medium text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-300">{{ __('passwords.passkey_remove') }}</button>
                        </div>
                      </div>
                    </template>
                  </dl>
                </div>

                {{-- Passkey: extension-only notice + crypto metadata --}}
                <div x-show="current.type === 'passkey'" x-cloak class="mb-3 space-y-3">
                  <x-alert variant="info" class="flex items-start gap-2">
                    <x-icon name="finger-print" class="mt-0.5 h-4 w-4 shrink-0" />
                    <p>{{ __('passwords.passkey_ext_only') }}</p>
                  </x-alert>
                  <dl class="divide-y divide-gray-100 overflow-hidden rounded-xl border border-gray-200 dark:divide-gray-800 dark:border-gray-800">
                    <div class="px-4 py-2.5" x-show="current.fields && current.fields.createdAt">
                      <dt class="text-xs font-semibold text-blue-600 dark:text-blue-400">{{ __('passwords.passkey_created') }}</dt>
                      <dd class="mt-0.5 text-sm text-gray-900 dark:text-gray-100" x-text="current.fields && current.fields.createdAt ? fmtDate(current.fields.createdAt) : ''"></dd>
                    </div>
                    <div class="px-4 py-2.5" x-show="current.fields && current.fields.alg">
                      <dt class="text-xs font-semibold text-blue-600 dark:text-blue-400">{{ __('passwords.passkey_algo') }}</dt>
                      <dd class="mt-0.5 text-sm text-gray-900 dark:text-gray-100" x-text="current.fields && current.fields.alg === -7 ? 'ES-256' : (current.fields && current.fields.alg ? String(current.fields.alg) : '')"></dd>
                    </div>
                  </dl>
                </div>

                {{-- Fields --}}
                <dl class="divide-y divide-gray-100 overflow-hidden rounded-xl border border-gray-200 dark:divide-gray-800 dark:border-gray-800">
                  <template x-for="[k, ft] in fieldsOf(current.type)" :key="'d' + k">
                    <div class="px-4 py-2.5" x-show="k !== 'totp' && (ft === 'checkbox' ? true : (ft === 'urls' ? (current.fields[k] || []).some((u) => u) : (current.fields[k] !== '' && current.fields[k] != null)))">
                      <dt class="text-xs font-semibold text-blue-600 dark:text-blue-400" x-text="fieldLabel(k)"></dt>
                      <dd class="mt-0.5 flex items-start gap-2">
                        <template x-if="ft === 'checkbox'"><span class="text-sm text-gray-900 dark:text-gray-100" x-text="current.fields[k] ? $binding[0] : $binding[1]" data-alpine-values="{{ json_encode([__('passwords.yes'), __('passwords.no')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span></template>
                        {{-- multi-url --}}
                        <template x-if="ft === 'urls'">
                          <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                            <template x-for="(u, i) in (current.fields[k] || [])" :key="i">
                              <span class="flex min-w-0 items-center gap-2">
                                <a :href="/^https?:\/\//.test(u) ? u : 'https://' + u" target="_blank" rel="noopener noreferrer" class="min-w-0 flex-1 break-all text-sm text-gray-900 dark:text-gray-100 underline hover:text-gray-600" x-text="u"></a>
                                <button type="button" @click="copy(u)" class="shrink-0 rounded-md p-1.5 text-gray-500 hover:bg-accent/5"><x-icon name="clipboard" class="h-4 w-4" /></button>
                              </span>
                            </template>
                          </div>
                        </template>
                        <template x-if="ft !== 'checkbox' && ft !== 'urls' && isSecret(k)">
                          <span class="flex min-w-0 flex-1 items-center gap-2">
                            <span class="min-w-0 flex-1 break-all font-mono text-sm text-gray-900 dark:text-gray-100 select-all" x-text="reveal[k] ? current.fields[k] : '••••••••••'"></span>
                            <button type="button" @click="toggleReveal(k)" :aria-label="reveal[k] ? $binding[0] : $binding[1]" class="shrink-0 rounded-md p-1.5 text-gray-500 hover:bg-accent/5" data-alpine-values="{{ json_encode([__('passwords.hide'), __('passwords.reveal')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"><x-icon x-show="!reveal[k]" name="eye" class="h-4 w-4" /><x-icon x-show="reveal[k]" name="eye-slash" class="h-4 w-4" /></button>
                            <button type="button" @click="showBig(current.fields[k])" title="{{ __('passwords.large_type') }}" class="shrink-0 rounded-md p-1.5 text-gray-500 hover:bg-accent/5"><x-icon name="arrows-pointing-out" class="h-4 w-4" /></button>
                            <button type="button" @click="copy(current.fields[k])" class="shrink-0 rounded-md p-1.5 text-gray-500 hover:bg-accent/5"><x-icon name="clipboard" class="h-4 w-4" /></button>
                          </span>
                        </template>
                        <template x-if="ft !== 'checkbox' && ft !== 'urls' && ! isSecret(k)">
                          <span class="flex min-w-0 flex-1 items-center gap-2">
                            <span class="min-w-0 flex-1 break-all text-sm text-gray-900 dark:text-gray-100" :class="ft === 'textarea' ? 'whitespace-pre-wrap' : ''" x-text="current.fields[k]"></span>
                            <button type="button" @click="copy(current.fields[k])" class="shrink-0 rounded-md p-1.5 text-gray-500 hover:bg-accent/5"><x-icon name="clipboard" class="h-4 w-4" /></button>
                          </span>
                        </template>
                      </dd>
                    </div>
                  </template>
                  {{-- Custom fields --}}
                  <template x-for="(c, i) in (current.custom || [])" :key="'c' + i">
                    <div class="px-4 py-2.5" x-show="c.value">
                      <dt class="text-xs font-semibold text-blue-600 dark:text-blue-400" x-text="c.label"></dt>
                      <dd class="mt-0.5 flex items-start gap-2">
                        <template x-if="customKind(c) === 'url'"><a :href="/^https?:\/\//.test(c.value) ? c.value : 'https://' + c.value" target="_blank" rel="noopener noreferrer" class="min-w-0 flex-1 break-all text-sm text-gray-900 dark:text-gray-100 underline hover:text-gray-600" x-text="c.value"></a></template>
                        <template x-if="customKind(c) !== 'url'"><span class="min-w-0 flex-1 break-all text-sm text-gray-900 dark:text-gray-100" :class="(customKind(c) === 'secret' ? 'font-mono ' : '') + (customKind(c) === 'multiline' ? 'whitespace-pre-wrap' : '')" x-text="(customKind(c) === 'secret' && ! reveal['c' + i]) ? '••••••••••' : c.value"></span></template>
                        <button type="button" x-show="customKind(c) === 'secret'" @click="toggleReveal('c' + i)" :aria-label="reveal['c' + i] ? $binding[0] : $binding[1]" class="shrink-0 rounded-md p-1.5 text-gray-500 hover:bg-accent/5" data-alpine-values="{{ json_encode([__('passwords.hide'), __('passwords.reveal')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"><x-icon x-show="!reveal['c' + i]" name="eye" class="h-4 w-4" /><x-icon x-show="reveal['c' + i]" name="eye-slash" class="h-4 w-4" /></button>
                        <button type="button" x-show="customKind(c) === 'secret'" @click="showBig(c.value)" title="{{ __('passwords.large_type') }}" class="shrink-0 rounded-md p-1.5 text-gray-500 hover:bg-accent/5"><x-icon name="arrows-pointing-out" class="h-4 w-4" /></button>
                        <button type="button" @click="copy(c.value)" class="shrink-0 rounded-md p-1.5 text-gray-500 hover:bg-accent/5"><x-icon name="clipboard" class="h-4 w-4" /></button>
                      </dd>
                    </div>
                  </template>
                </dl>

                {{-- Version history: collapsible, under the fields (1Password-style) --}}
                <div x-show="(current.versions || []).length" x-cloak class="mt-4">
                  <button type="button" @click="historyOpen = ! historyOpen" class="flex w-full items-center gap-2 rounded-lg px-1 py-2 text-left text-xs font-medium text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200">
                    <span class="transition-transform" :class="historyOpen ? 'rotate-90' : ''"><x-icon name="chevron-right" class="h-4 w-4" /></span>
                    <span class="flex-1" x-text="$binding[0] + ' ' + fmtDate(current.updated || current.created)" data-alpine-values="{{ json_encode([__('passwords.updated')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
                    <span class="rounded-full bg-gray-100 px-1.5 text-[11px] text-gray-500 dark:bg-gray-800 dark:text-gray-400" x-text="(current.versions || []).length"></span>
                  </button>
                  <ul x-show="historyOpen" x-cloak class="mt-1 space-y-1.5 border-l border-gray-100 pl-3 dark:border-gray-800">
                    <template x-for="(v, i) in (current.versions || [])" :key="i">
                      <li class="rounded-lg px-2 py-1.5 hover:bg-accent/5">
                        <div class="flex items-center justify-between gap-2">
                          <span class="text-xs tabular-nums text-gray-500 dark:text-gray-400" x-text="fmtDate(v.at)"></span>
                          <button type="button" x-show="canEditCurrent()" @click="restoreVersion(v)" class="rounded-md px-2 py-0.5 text-[11px] font-medium text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">{{ __('passwords.version_restore') }}</button>
                        </div>
                        <template x-if="Object.keys(versionDiff(i)).length">
                          <pre class="mt-1 overflow-x-auto rounded-md bg-gray-50 p-2 font-mono text-[11px] leading-snug text-gray-700 dark:bg-gray-800 dark:text-gray-300" x-text="JSON.stringify(versionDiff(i), null, 2)"></pre>
                        </template>
                      </li>
                    </template>
                  </ul>
                </div>
              </div>
            </template>

            {{-- Empty --}}
            <template x-if="! draft && ! current">
              <div class="flex h-full min-h-[40vh] flex-col items-center justify-center p-12 text-center">
                <x-icon name="key" class="h-10 w-10 text-gray-300 dark:text-gray-600" />
                <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('passwords.pick_hint') }}</p>
              </div>
            </template>
          </section>
        </div>

        {{-- Share vault dialog (manager only) --}}
        <x-dialog show="shareDialog.open" close="closeShareDialog()" layer="z-[961]">
          <div class="relative ll-dialog-wide rounded-2xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] p-5 shadow-xl">
            <div class="flex items-center justify-between">
              <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ __('passwords.share_vault') }}</h3>
              <button type="button" @click="closeShareDialog()" class="rounded p-1 text-gray-400 hover:bg-accent/5"><x-icon name="x-mark" class="h-5 w-5" /></button>
            </div>
            <div class="mt-4 space-y-3">
              <x-share-recipient />
            </div>
            <div class="mt-5 flex justify-end gap-2">
              <button type="button" @click="closeShareDialog()" class="rounded-md px-4 py-2 text-sm font-medium text-gray-500 hover:bg-accent/5">{{ __('passwords.cancel') }}</button>
              <x-button variant="primary" x-show="shareDialog.resolved && shareDialog.fingerprintStatus !== 'changed'" @click="confirmShare()" ::disabled="shareDialog.sharing">
                <span x-text="shareDialog.sharing ? '…' : $binding[0]" data-alpine-values="{{ json_encode([__('passwords.share')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
              </x-button>
            </div>
          </div>
        </x-dialog>

        {{-- Password generator modal --}}
        <x-dialog show="gen.open" close="gen.open = false" layer="z-[961]">
          <div class="relative ll-dialog-wide rounded-2xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] p-5 shadow-xl">
            <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ __('passwords.generate') }}</h3>

            {{-- Live preview --}}
            <div class="mt-4 flex items-center gap-2 rounded-lg border border-gray-200 dark:border-gray-800 bg-gray-50 dark:bg-gray-800/60 p-3">
              <span class="min-w-0 flex-1 break-all font-mono text-sm text-gray-900 dark:text-gray-100" x-text="gen.preview"></span>
              <button type="button" @click="regen()" title="{{ __('passwords.gen_regen') }}" class="shrink-0 rounded-md p-1.5 text-gray-500 hover:bg-gray-200 dark:hover:bg-gray-700"><x-icon name="arrow-path" class="h-4 w-4" /></button>
              <button type="button" @click="copy(gen.preview)" title="{{ __('passwords.copy') }}" class="shrink-0 rounded-md p-1.5 text-gray-500 hover:bg-gray-200 dark:hover:bg-gray-700"><x-icon name="clipboard" class="h-4 w-4" /></button>
            </div>
            {{-- Strength bar (generator) --}}
            <div x-show="strengthScore !== null" class="mt-2">
              <div class="flex items-center gap-2">
                <div class="flex flex-1 gap-0.5">
                  <template x-for="i in [0,1,2,3,4]" :key="i">
                    <div class="h-1.5 flex-1 rounded-full transition-colors"
                         :class="strengthScore >= i ? (['bg-red-500','bg-orange-500','bg-yellow-500','bg-lime-500','bg-green-500'][strengthScore]) : 'bg-gray-200 dark:bg-gray-700'"></div>
                  </template>
                </div>
                <span class="text-xs text-gray-500 dark:text-gray-400 shrink-0" x-text="strengthLabel"></span>
              </div>
              <div x-show="crackTime" class="mt-0.5 text-xs text-gray-400">{{ __('passwords.crack_time') }}: <span x-text="crackTime"></span></div>
            </div>

            {{-- Mode toggle --}}
            <div class="mt-4 flex rounded-lg bg-gray-100 dark:bg-gray-800 p-0.5 text-sm">
              <button type="button" @click="gen.mode = 'chars'; regen()" :class="gen.mode === 'chars' ? 'bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 shadow' : 'text-gray-500'" class="flex-1 rounded-md px-3 py-1.5 font-medium">{{ __('passwords.gen_chars') }}</button>
              <button type="button" @click="gen.mode = 'words'; regen()" :class="gen.mode === 'words' ? 'bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 shadow' : 'text-gray-500'" class="flex-1 rounded-md px-3 py-1.5 font-medium">{{ __('passwords.gen_words') }}</button>
            </div>

            {{-- Character options --}}
            <div x-show="gen.mode === 'chars'" x-cloak class="mt-4">
              <label class="block text-xs text-gray-500 dark:text-gray-400">{{ __('passwords.length') }}: <span class="font-medium text-gray-700 dark:text-gray-300" x-text="gen.length"></span>
                <input type="range" min="8" max="64" x-model.number="gen.length" @input="regen()" class="mt-1 w-full">
              </label>
              <div class="mt-3 grid grid-cols-2 gap-2 text-sm text-gray-700 dark:text-gray-300">
                <label class="flex items-center gap-2"><input type="checkbox" x-model="gen.upper" @change="regen()" class="rounded border-gray-300 dark:border-gray-600 text-gray-900 focus:ring-0">A-Z</label>
                <label class="flex items-center gap-2"><input type="checkbox" x-model="gen.lower" @change="regen()" class="rounded border-gray-300 dark:border-gray-600 text-gray-900 focus:ring-0">a-z</label>
                <label class="flex items-center gap-2"><input type="checkbox" x-model="gen.digits" @change="regen()" class="rounded border-gray-300 dark:border-gray-600 text-gray-900 focus:ring-0">0-9</label>
                <label class="flex items-center gap-2"><input type="checkbox" x-model="gen.symbols" @change="regen()" class="rounded border-gray-300 dark:border-gray-600 text-gray-900 focus:ring-0">!@#</label>
                <label class="col-span-2 flex items-center gap-2"><input type="checkbox" x-model="gen.similar" @change="regen()" class="rounded border-gray-300 dark:border-gray-600 text-gray-900 focus:ring-0">{{ __('passwords.gen_similar') }}</label>
              </div>
            </div>

            {{-- Memorable-word options --}}
            <div x-show="gen.mode === 'words'" x-cloak class="mt-4 space-y-3">
              <label class="block text-xs text-gray-500 dark:text-gray-400">{{ __('passwords.gen_wordcount') }}: <span class="font-medium text-gray-700 dark:text-gray-300" x-text="gen.words"></span>
                <input type="range" min="3" max="8" x-model.number="gen.words" @input="regen()" class="mt-1 w-full">
              </label>
              <div class="grid grid-cols-2 gap-3">
                <label class="block text-xs text-gray-500 dark:text-gray-400">{{ __('passwords.gen_language') }}
                  <select x-model="gen.lang" @change="regen()" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent">
                    <template x-for="l in genLangs" :key="l"><option :value="l" x-text="l.toUpperCase()"></option></template>
                  </select>
                </label>
                <label class="block text-xs text-gray-500 dark:text-gray-400">{{ __('passwords.gen_separator') }}
                  <select x-model="gen.sep" @change="regen()" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent">
                    <option value="-">-</option><option value=".">.</option><option value="_">_</option><option value="space">{{ __('passwords.gen_sep_space') }}</option><option value="">{{ __('passwords.gen_sep_none') }}</option>
                  </select>
                </label>
              </div>
              <div class="grid grid-cols-2 gap-2 text-sm text-gray-700 dark:text-gray-300">
                <label class="flex items-center gap-2"><input type="checkbox" x-model="gen.capitalize" @change="regen()" class="rounded border-gray-300 dark:border-gray-600 text-gray-900 focus:ring-0">{{ __('passwords.gen_capitalize') }}</label>
                <label class="flex items-center gap-2"><input type="checkbox" x-model="gen.number" @change="regen()" class="rounded border-gray-300 dark:border-gray-600 text-gray-900 focus:ring-0">{{ __('passwords.gen_number') }}</label>
              </div>
            </div>

            <div class="mt-5 flex justify-end gap-2">
              <button type="button" @click="gen.open = false" class="rounded-md px-4 py-2 text-sm font-medium text-gray-500 hover:bg-accent/5">{{ __('passwords.cancel') }}</button>
              <x-button variant="primary" @click="applyGen()" x-text="gen.target ? $binding[0] : $binding[1]"  data-alpine-values="{{ json_encode([__('passwords.generate_apply'), __('passwords.copy')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"/>
            </div>
          </div>
        </x-dialog>

        {{-- Import modal --}}
        <x-dialog show="importOpen" close="_closeImport()" layer="z-[961]">
          <div class="relative ll-dialog-wide rounded-2xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] p-5 shadow-xl">
            <div class="flex items-center justify-between"><h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ __('passwords.import') }}</h3><button type="button" @click="_closeImport()" class="rounded p-1 text-gray-400 hover:bg-accent/5"><x-icon name="x-mark" class="h-5 w-5" /></button></div>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('passwords.import_intro') }}</p>
            <label class="mt-4 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('passwords.import_format') }}
              <select x-model="importFormat" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent">
                <option value="auto">{{ __('passwords.fmt_auto') }}</option>
                <option value="ledgerline_encrypted">{{ __('passwords.fmt_ledgerline_encrypted') }}</option>
                <option value="bitwarden_json">{{ __('passwords.fmt_bitwarden_json') }}</option>
                <option value="bitwarden_csv">{{ __('passwords.fmt_bitwarden_csv') }}</option>
                <option value="onepassword">{{ __('passwords.fmt_onepassword') }}</option>
                <option value="lastpass">{{ __('passwords.fmt_lastpass') }}</option>
                <option value="keepass">{{ __('passwords.fmt_keepass') }}</option>
                <option value="generic">{{ __('passwords.fmt_generic') }}</option>
              </select>
            </label>
            <label class="mt-3 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('passwords.import_target_vault') }}
              <select x-model="importFolderId" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent">
                <template x-for="f in folders" :key="'imp' + f.id"><option :value="f.id" x-text="f.name"></option></template>
              </select>
            </label>
            <p class="mt-1 text-[11px] text-gray-400">{{ __('passwords.import_folder_note') }}</p>
            <label x-show="importFormat === 'ledgerline_encrypted'" x-cloak class="mt-4 block text-xs font-medium text-gray-500 dark:text-gray-400">
              {{ __('passwords.export_passphrase') }}
              <input type="password" x-model="importPassphrase" autocomplete="off" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm">
            </label>
            <div class="mt-4">
              <input type="file" accept=".json,.csv,text/csv,application/json" @change="importFile($event)" :disabled="importing || (importFormat === 'ledgerline_encrypted' && !importPassphrase.trim())" aria-label="{{ __('passwords.import_file') }}" class="block w-full text-sm text-gray-600 dark:text-gray-300 file:mr-3 file:rounded-md file:border-0 file:ll-accent file:px-3 file:py-2 file:text-sm file:font-medium">
            </div>
            <p x-show="importing" x-cloak class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('passwords.import_running') }}</p>
            <p x-show="importResult && importResult.ok" x-cloak class="mt-3 text-sm text-green-600 dark:text-green-400" x-text="$binding[0].replace('{n}', importResult ? importResult.count : 0)" data-alpine-values="{{ json_encode([__('passwords.import_done', ['count' => '{n}'])], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></p>
            <p x-show="importResult && !importResult.ok && !importResult.unsupported && !importResult.pending" x-cloak class="mt-3 text-sm text-red-600 dark:text-red-400">{{ __('passwords.import_failed') }}</p>
            <p x-show="importResult?.pending" x-cloak role="alert" class="mt-3 text-sm text-amber-700 dark:text-amber-400">{{ __('passwords.import_ledgerline_pending') }}</p>
            <p x-show="importResult?.unsupported" x-cloak role="alert" class="mt-3 text-sm text-red-600 dark:text-red-400">{{ __('passwords.import_ledgerline_unsupported') }}</p>
            <p class="mt-3 text-[11px] leading-relaxed text-gray-400">{{ __('passwords.import_hint') }}</p>
            <div class="mt-4 flex justify-end">
              <button type="button" @click="_closeImport()" class="rounded-md px-4 py-2 text-sm font-medium text-gray-500 hover:bg-accent/5">{{ __('passwords.close') }}</button>
            </div>
          </div>
        </x-dialog>

        {{-- Export modal --}}
        <x-dialog show="exportOpen" close="_closeExport()" layer="z-[961]">
          <div class="relative ll-dialog-wide rounded-2xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] p-5 shadow-xl">
            <div class="flex items-center justify-between">
              <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ __('passwords.export') }}</h3>
              <button type="button" @click="_closeExport()" class="rounded p-1 text-gray-400 hover:bg-accent/5"><x-icon name="x-mark" class="h-5 w-5" /></button>
            </div>
            <p class="mt-1 text-xs text-gray-400">{{ __('passwords.export_shared_note') }}</p>

            {{-- Plaintext section --}}
            <div class="mt-4 rounded-xl border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20 p-3">
              <p class="text-xs font-medium text-amber-800 dark:text-amber-300">{{ __('passwords.export_plaintext') }}</p>
              <p class="mt-1 text-xs leading-relaxed text-amber-700 dark:text-amber-400">{{ __('passwords.export_warning') }}</p>
              <label class="mt-2 flex items-start gap-2 text-xs text-amber-800 dark:text-amber-300">
                <input type="checkbox" x-model="exportConfirmed" class="mt-0.5 rounded border-amber-400 text-amber-600 focus:ring-0">
                <span>{{ __('passwords.export_confirm') }}</span>
              </label>
              <div x-show="exportConfirmed" x-cloak class="mt-3 flex gap-2">
                <x-button variant="primary" size="sm" icon="document-arrow-down" @click="exportJson()" ::disabled="exportWorking">
                  {{ __('passwords.export_json') }}
                </x-button>
                <x-button variant="primary" size="sm" icon="document-text" @click="exportCsv()" ::disabled="exportWorking">
                  {{ __('passwords.export_csv') }}
                </x-button>
              </div>
            </div>

            {{-- Encrypted section --}}
            <div class="mt-4 rounded-lg border border-gray-200 dark:border-gray-800 p-3">
              <p class="text-xs font-medium text-gray-700 dark:text-gray-300">{{ __('passwords.export_encrypted') }}</p>
              <label class="mt-2 flex items-start gap-2 text-xs text-gray-700 dark:text-gray-300">
                <input type="checkbox" x-model="exportTransferOnly" :disabled="exportWorking" class="mt-0.5 rounded text-accent focus:ring-accent">
                <span>{{ __('passwords.export_transfer_only') }}</span>
              </label>
              <template x-if="exportTransferOnly">
                <p class="mt-2 text-xs text-gray-600 dark:text-gray-400" role="status"
                   x-text="$binding[0].replace(':included', exportTransferCounts.included).replace(':omitted', exportTransferCounts.omitted)" data-alpine-values="{{ json_encode([__('passwords.export_transfer_counts')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></p>
              </template>
              <div class="mt-2 flex items-center gap-2">
                <input type="password" x-model="exportPassphrase" placeholder="{{ __('passwords.export_passphrase') }}" class="block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-accent focus:ring-accent">
                <button type="button" @click="exportEncrypted()" :disabled="exportWorking || ! exportPassphrase.trim() || (exportTransferOnly && !exportTransferCounts.included)" aria-label="{{ __('passwords.export_encrypted') }}" class="shrink-0 rounded-md ll-accent px-3 py-2 text-sm font-medium text-white disabled:opacity-50">
                  <x-icon name="lock-closed" class="h-4 w-4" />
                </button>
              </div>
            </div>

            <p x-show="exportDone" x-cloak class="mt-3 text-sm font-medium text-green-600 dark:text-green-400" x-text="exportDone"></p>
            <p x-show="exportError" x-cloak class="mt-3 text-sm font-medium text-red-600 dark:text-red-400" x-text="exportError"></p>
            <div class="mt-4 flex justify-end">
              <button type="button" @click="_closeExport()" class="rounded-md px-4 py-2 text-sm font-medium text-gray-500 hover:bg-accent/5">{{ __('passwords.close') }}</button>
            </div>
          </div>
        </x-dialog>

        {{-- Reset password manager (destructive, type-to-confirm) --}}
        <x-dialog show="resetOpen" close="_closeReset()" layer="z-[962]">
          <div class="relative w-full max-w-md rounded-2xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] p-5 shadow-xl">
            <div class="flex items-center justify-between">
              <h3 class="text-base font-semibold text-red-600 dark:text-red-400">{{ __('passwords.reset_title') }}</h3>
              <button type="button" @click="_closeReset()" class="rounded p-1 text-gray-400 hover:bg-accent/5"><x-icon name="x-mark" class="h-5 w-5" /></button>
            </div>
            <div class="mt-3 rounded-xl border border-red-200 dark:border-red-800 bg-red-50 dark:bg-red-900/20 p-3">
              <p class="text-xs leading-relaxed text-red-700 dark:text-red-300">{{ __('passwords.reset_warning') }}</p>
              <p class="mt-2 text-xs text-red-600/80 dark:text-red-400/80">{{ __('passwords.reset_shared_note') }}</p>
            </div>
            <label class="mt-4 block text-xs text-gray-600 dark:text-gray-400">{{ __('passwords.reset_confirm_prompt', ['word' => __('passwords.reset_confirm_word')]) }}
              <input type="text" x-model="resetConfirmText" autocomplete="off" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm focus:border-red-500 focus:ring-red-500">
            </label>
            <div class="mt-4 flex justify-end gap-2">
              <button type="button" @click="_closeReset()" class="rounded-md px-4 py-2 text-sm font-medium text-gray-500 hover:bg-accent/5">{{ __('passwords.close') }}</button>
              <button type="button" @click="resetVault()" :disabled="resetWorking || resetConfirmText !== $binding[0]" class="inline-flex items-center gap-1.5 rounded-md bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700 disabled:opacity-40" data-alpine-values="{{ json_encode([__('passwords.reset_confirm_word')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}">
                <x-icon name="trash" class="h-4 w-4" />{{ __('passwords.reset_button') }}
              </button>
            </div>
          </div>
        </x-dialog>

        {{-- Large-type view (readable, colour-coded, mono) --}}
        <x-dialog show="bigType.open" close="closeBig()" shade="bg-white/95 dark:bg-gray-950/95" :aria-label="__('passwords.large_type')">
          <div class="relative w-full max-w-3xl text-center" @click.stop>
            <p class="mb-6 text-xs uppercase tracking-wide text-gray-400">{{ __('passwords.large_type') }}</p>
            <p class="break-all font-mono text-4xl leading-relaxed tracking-widest sm:text-5xl">
              <template x-for="(ch, i) in bigChars()" :key="i"><span :class="ch.cls" x-text="ch.c === ' ' ? ' ' : ch.c"></span></template>
            </p>
            <x-button variant="primary" @click="closeBig()" class="mt-8">{{ __('passwords.close') }}</x-button>
          </div>
        </x-dialog>

        {{-- Manage vault members panel --}}
        <template x-if="managingVaultId !== null">
          <x-dialog show="managingVaultId !== null" close="managingVaultId = null">
            <div class="relative ll-dialog-wide rounded-2xl border border-black/[0.06] dark:border-white/10 bg-white dark:bg-[#1c1c1e] shadow-xl">
              <div class="flex items-center justify-between border-b border-gray-100 dark:border-gray-800 px-5 py-4">
                <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('passwords.manage_members') }}</h2>
                <button type="button" @click="managingVaultId = null" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-300"><x-icon name="x-mark" class="h-5 w-5" /></button>
              </div>
              <template x-if="managingVaultLoading">
                <div class="px-5 py-8 text-center text-sm text-gray-400">
                  <span class="animate-spin inline-block"><x-icon name="arrow-path" class="h-5 w-5" /></span>
                </div>
              </template>
              <template x-if="!managingVaultLoading">
                <div>
                  <template x-if="rotatingKeys">
                    <div class="px-5 py-4 text-center text-sm text-gray-500 dark:text-gray-400">
                      <span class="animate-spin inline-block mr-2"><x-icon name="arrow-path" class="h-4 w-4 inline" /></span>
                      <span>{{ __('passwords.rotating_keys') }}</span>
                    </div>
                  </template>
                  <template x-if="!rotatingKeys">
                    <ul class="divide-y divide-gray-100 dark:divide-gray-800 max-h-80 overflow-y-auto">
                      <template x-for="m in managingVaultMembers" :key="m.id">
                        <li class="flex items-center gap-3 px-5 py-3">
                          <x-icon name="user" class="h-5 w-5 shrink-0 text-gray-400" />
                          <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate" x-text="m.email || m.name || ('#' + m.user_id)"></p>
                            <p class="text-xs text-gray-400 font-mono truncate" x-text="m.recipient_fingerprint ? m.recipient_fingerprint.slice(0,16) + '…' : '—'"></p>
                          </div>
                          <span class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-medium"
                                :class="m.role === 'manager' ? 'bg-blue-100 dark:bg-blue-900/40 text-blue-700 dark:text-blue-300' : (m.role === 'editor' ? 'bg-green-100 dark:bg-green-900/40 text-green-700 dark:text-green-300' : 'bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-400')"
                                x-text="m.role === 'manager' ? $binding[0] : (m.role === 'editor' ? $binding[1] : $binding[2])" data-alpine-values="{{ json_encode([__('passwords.role_manager'), __('passwords.role_editor'), __('passwords.role_viewer')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
                          <span class="shrink-0 text-[10px]"
                                :class="m.status === 'active' ? 'text-green-600 dark:text-green-400' : 'text-amber-500'"
                                x-text="m.status === 'active' ? $binding[0] : $binding[1]" data-alpine-values="{{ json_encode([__('passwords.member_status_active'), __('passwords.member_status_pending')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></span>
                          <button type="button"
                                  @click="removeMember(m.id, m.user_id)"
                                  title="{{ __('passwords.remove_member') }}"
                                  class="shrink-0 rounded-md p-1 text-gray-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20">
                            <x-icon name="trash" class="h-4 w-4" />
                          </button>
                        </li>
                      </template>
                    </ul>
                  </template>
                </div>
              </template>
              <div class="border-t border-gray-100 dark:border-gray-800 px-5 py-3 flex justify-end">
                <button type="button" @click="managingVaultId = null" class="rounded-md px-3 py-1.5 text-sm font-medium text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800">{{ __('passwords.close') }}</button>
              </div>
            </div>
          </x-dialog>
        </template>
      </div>
    </template>
  </div>
</x-layouts.app>
