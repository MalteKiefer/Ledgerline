<?php

declare(strict_types=1);

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountTransferController;
use App\Http\Controllers\Api\CalendarReminderController;
use App\Http\Controllers\ClientOnlyController;
use App\Http\Controllers\ContactBlobController;
use App\Http\Controllers\ContactsStoreController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DevicePairingController;
use App\Http\Controllers\ExploreBlobController;
use App\Http\Controllers\ExploreController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\FileShareController;
use App\Http\Controllers\FilesStoreController;
use App\Http\Controllers\GalleryBlobController;
use App\Http\Controllers\GalleryController;
use App\Http\Controllers\GalleryShareController;
use App\Http\Controllers\GalleryStoreController;
use App\Http\Controllers\InviteLinkController;
use App\Http\Controllers\InvoiceBlobController;
use App\Http\Controllers\InvoicesStoreController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MailBlobController;
use App\Http\Controllers\MailEnvelopeController;
use App\Http\Controllers\MailMessageController;
use App\Http\Controllers\MailTrashController;
use App\Http\Controllers\MetricsController;
use App\Http\Controllers\ModuleStoreController;
use App\Http\Controllers\NoteBlobController;
use App\Http\Controllers\NotesStoreController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PasswordBlobController;
use App\Http\Controllers\PasswordLinkController;
use App\Http\Controllers\PasswordsStoreController;
use App\Http\Controllers\PreferencesController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicShareController;
use App\Http\Controllers\PublicShareHandoffController;
use App\Http\Controllers\Settings\BackupController as SettingsBackupController;
use App\Http\Controllers\Settings\CompanyController as SettingsCompanyController;
use App\Http\Controllers\Settings\ContactsController as SettingsContactsController;
use App\Http\Controllers\Settings\FilesController as SettingsFilesController;
use App\Http\Controllers\Settings\GroupsController as SettingsGroupsController;
use App\Http\Controllers\Settings\NotificationsController as SettingsNotificationsController;
use App\Http\Controllers\Settings\SecurityController as SettingsSecurityController;
use App\Http\Controllers\Settings\SecurityLogController;
use App\Http\Controllers\Settings\SettingsController;
use App\Http\Controllers\Settings\SystemController;
use App\Http\Controllers\Settings\UsersController as SettingsUsersController;
use App\Http\Controllers\SharedFolderBlobController;
use App\Http\Controllers\SharedVaultController;
use App\Http\Controllers\SharedVaultMemberController;
use App\Http\Controllers\SharedVaultOwnershipController;
use App\Http\Controllers\SharedVaultStoreController;
use App\Http\Controllers\ThemeController;
use App\Http\Controllers\TwoFactorDirectoryController;
use App\Http\Controllers\UserKeyController;
use App\Http\Controllers\VaultController;
use App\Http\Middleware\RequireCurrentPassword;
use Illuminate\Support\Facades\Route;

// The root simply forwards to the dashboard; unauthenticated visitors are then
// redirected to the login page by the "auth" middleware.
Route::get('/', static fn () => redirect()->route('dashboard'));

// Prometheus metrics for external scraping — no session; guarded by its own
// token (OPS_METRICS_TOKEN) and disabled when unset. Rate-limited.
Route::get('/metrics', [MetricsController::class, 'index'])->middleware('throttle:60,1')->name('metrics');

// Public, unauthenticated gallery-album share links. Zero-knowledge: the server
// only serves the sealed manifest + opaque ciphertext blobs on the owner's
// allow-list; the decryption key rides in the URL fragment and never arrives
// here. The optional password gate is hard-throttled; blob/manifest reads are
// generous (a shared album loads many thumbnails).
// Public share token is Str::random(22) → [A-Za-z0-9]. Constrain the param so a
// crafted token (quotes/percent-encodings) 404s instead of being reflected into the
// share view — defence in depth against reflected XSS through the token.
Route::prefix('s/{token}')->name('public.share.')->whereAlphaNumeric('token')->group(function (): void {
    Route::get('/', [PublicShareController::class, 'show'])->middleware('throttle:120,1')->name('show');
    Route::get('/meta', [PublicShareController::class, 'meta'])->middleware('throttle:120,1')->name('meta');
    Route::post('/unlock', ClientOnlyController::class)->middleware('throttle:10,1')->name('unlock');
    Route::get('/manifest', [PublicShareController::class, 'manifest'])->middleware('throttle:120,1')->name('manifest');
    Route::get('/blob/{ref}', [PublicShareController::class, 'blob'])->middleware('throttle:3000,1')->name('blob');
});

// First-party auth (login, registration, password reset, email verification,
// two-factor) is owned by Laravel Fortify — see FortifyServiceProvider.

// Link credentials arrive in POST bodies only, never in the request target.
Route::get('/invite/{invite}', [InviteLinkController::class, 'show'])->whereNumber('invite')->middleware('throttle:20,1')->name('invite.show');
Route::post('/invite/{invite}/check', [InviteLinkController::class, 'check'])->whereNumber('invite')->middleware('throttle:20,1')->name('invite.check');
Route::post('/invite/{invite}', [InviteLinkController::class, 'store'])->whereNumber('invite')->middleware('throttle:10,1')->name('invite.store');
Route::post('/reset-password/check', [PasswordLinkController::class, 'check'])->middleware(['guest', 'throttle:10,1'])->name('password.check');

// Authenticated routes.
Route::middleware('auth')->group(function (): void {
    Route::get('/dashboard', DashboardController::class)->middleware('module:dashboard')->name('dashboard');
    Route::post('/locale', [LocaleController::class, 'update'])->name('locale.update');
    Route::post('/theme', [ThemeController::class, 'update'])->name('theme.update');
    Route::post('/preferences', [PreferencesController::class, 'update'])->name('preferences.update');
    // Profile = the iOS-style personal hub; each section is its own sub-page.
    Route::get('/profile', [ProfileController::class, 'index'])->name('profile');
    Route::get('/profile/account', [ProfileController::class, 'account'])->name('profile.account');
    Route::get('/profile/devices', [ProfileController::class, 'devices'])->name('profile.devices');
    Route::get('/profile/sessions', [ProfileController::class, 'sessions'])->name('profile.sessions');
    Route::get('/profile/encryption', [ProfileController::class, 'encryption'])->name('profile.encryption');
    Route::get('/profile/mail-keys', [ProfileController::class, 'mailKeys'])->middleware('module:mail')->name('profile.mail-keys');
    Route::get('/profile/security', [ProfileController::class, 'security'])->middleware(['password.confirm', 'cache.headers:no_store'])->name('profile.security');
    Route::get('/profile/appearance', [ProfileController::class, 'appearance'])->name('profile.appearance');
    Route::get('/profile/calendar', [ProfileController::class, 'calendar'])->middleware('module:calendar')->name('profile.calendar');
    Route::get('/profile/export', [ProfileController::class, 'exportPage'])->name('profile.export');
    Route::get('/profile/public-link-transfers', [PublicShareHandoffController::class, 'index'])->name('profile.public-link-transfers');
    Route::post('/account/public-links/{token}/offer', [PublicShareHandoffController::class, 'offer'])
        ->middleware(['throttle:5,1,public-handoff-offer:', RequireCurrentPassword::class])->name('account.public-handoffs.offer');
    Route::post('/account/public-link-transfers/{id}/accept', [PublicShareHandoffController::class, 'accept'])
        ->whereUuid('id')->middleware(['throttle:5,1,public-handoff-accept:', RequireCurrentPassword::class])->name('account.public-handoffs.accept');
    Route::post('/account/public-link-transfers/{id}/advance', [PublicShareHandoffController::class, 'advance'])
        ->whereUuid('id')->middleware('throttle:120,1,public-handoff-copy:')->name('account.public-handoffs.advance');
    Route::delete('/account/public-link-transfers/{id}', [PublicShareHandoffController::class, 'cancel'])
        ->whereUuid('id')->middleware('throttle:20,1,public-handoff-cancel:')->name('account.public-handoffs.cancel');
    Route::get('/profile/danger', [ProfileController::class, 'danger'])->name('profile.danger');
    Route::get('/profile/avatar', ClientOnlyController::class)->name('profile.avatar');
    Route::post('/profile/avatar', ClientOnlyController::class)->middleware('throttle:30,1')->name('profile.avatar.store');
    Route::delete('/profile/avatar', ClientOnlyController::class)->middleware('throttle:30,1')->name('profile.avatar.destroy');
    // Self-service account: GDPR export, session revocation, account erasure.
    Route::get('/account/export', [AccountController::class, 'export'])->middleware('throttle:6,1')->name('account.export');
    Route::get('/account/transfer', [AccountTransferController::class, 'snapshot'])->middleware('throttle:8,1,account-transfer-snapshot:')->name('account.transfer.snapshot');
    Route::post('/account/transfer/begin', [AccountTransferController::class, 'begin'])
        ->middleware(['throttle:3,1,account-transfer-begin:', RequireCurrentPassword::class])->name('account.transfer.begin');
    Route::get('/account/transfer/{run}', [AccountTransferController::class, 'status'])
        ->whereUuid('run')->middleware('throttle:15,1,account-transfer-status:')->name('account.transfer.status');
    Route::post('/account/transfer/{run}', [AccountTransferController::class, 'receive'])
        ->whereUuid('run')->middleware('throttle:6,1,account-transfer-receive:')->name('account.transfer.receive');
    Route::post('/account/transfer/{run}/objects/{module}', [AccountTransferController::class, 'stage'])
        ->whereUuid('run')->whereIn('module', ['files', 'gallery', 'notes', 'passwords', 'invoices', 'contacts', 'explore', 'mail'])
        ->middleware('throttle:3000,1,account-transfer-stage:')->name('account.transfer.stage');
    Route::get('/account/transfer/{run}/objects/{blob}', [AccountTransferController::class, 'staged'])
        ->whereUuid(['run', 'blob'])->middleware('throttle:3000,1,account-transfer-read:')->name('account.transfer.staged');
    Route::get('/account/shared-ownership', [SharedVaultOwnershipController::class, 'index'])
        ->middleware('throttle:30,1,shared-ownership-index:')->name('account.shared-ownership.index');
    Route::post('/account/shared-ownership/vault/{vault}', [SharedVaultOwnershipController::class, 'offer'])
        ->middleware(['throttle:12,1,shared-ownership-change:', RequireCurrentPassword::class])->name('account.shared-ownership.offer');
    Route::post('/account/shared-ownership/offer/{offer}', [SharedVaultOwnershipController::class, 'accept'])
        ->whereUuid('offer')->middleware(['throttle:12,1,shared-ownership-change:', RequireCurrentPassword::class])->name('account.shared-ownership.accept');
    Route::post('/account/transfer/{run}/multipart/{module}/begin', [AccountTransferController::class, 'multipartBegin'])
        ->whereUuid('run')->whereIn('module', ['files', 'gallery'])
        ->middleware('throttle:120,1,account-transfer-multipart-start:')->name('account.transfer.multipart.begin');
    Route::post('/account/transfer/{run}/multipart/{blob}/parts/{part}', [AccountTransferController::class, 'multipartPart'])
        ->whereUuid(['run', 'blob'])->where('part', '[1-9][0-9]{0,2}')
        ->middleware('throttle:3000,1,account-transfer-multipart-part:')->name('account.transfer.multipart.part');
    Route::post('/account/transfer/{run}/multipart/{blob}/complete', [AccountTransferController::class, 'multipartComplete'])
        ->whereUuid(['run', 'blob'])
        ->middleware('throttle:120,1,account-transfer-multipart-complete:')->name('account.transfer.multipart.complete');
    Route::delete('/account/shared-ownership/offer/{offer}', [SharedVaultOwnershipController::class, 'cancel'])
        ->whereUuid('offer')->middleware(['throttle:12,1,shared-ownership-change:', RequireCurrentPassword::class])->name('account.shared-ownership.cancel');
    Route::delete('/account/other-devices', [AccountController::class, 'revokeOtherDevices'])->middleware('throttle:5,1,device-loss:')->name('account.devices.revoke-others');
    Route::delete('/account/sessions/{id}', [AccountController::class, 'revokeSession'])->name('account.sessions.revoke');
    Route::delete('/account', [AccountController::class, 'destroy'])->middleware(['throttle:10,1,account-delete:', RequireCurrentPassword::class])->name('account.destroy');

    // QR device pairing: the signed-in owner authorises a new mobile device by
    // approving the code it scanned from the profile page (see routes/api.php).
    Route::post('/device-pairings', [DevicePairingController::class, 'store'])->middleware('throttle:60,1')->name('device-pairings.store');
    // Copy/paste pairing for the command-line client — same state machine, code shown as text.
    Route::post('/device-pairings/cli', [DevicePairingController::class, 'storeCli'])->middleware('throttle:60,1')->name('device-pairings.store-cli');
    Route::get('/device-pairings/{devicePairing}', [DevicePairingController::class, 'show'])->middleware('throttle:120,1')->name('device-pairings.show');
    Route::post('/device-pairings/{devicePairing}/approve', [DevicePairingController::class, 'approve'])->name('device-pairings.approve');
    Route::post('/device-pairings/{devicePairing}/reject', [DevicePairingController::class, 'reject'])->name('device-pairings.reject');
    Route::get('/devices', [DevicePairingController::class, 'devices'])->name('devices.index');
    Route::delete('/devices/{token}', [DevicePairingController::class, 'revokeDevice'])->middleware('throttle:60,1')->name('devices.revoke');
    Route::post('/devices/{token}/wipe', [DevicePairingController::class, 'wipeDevice'])->middleware('throttle:60,1')->name('devices.wipe');

    // Local in-app notifications (bell menu).
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');

    // Settings.
    Route::get('/settings', SettingsController::class)->name('settings');

    // Per-user Files preferences (version-history depth).
    Route::get('/settings/contacts', [SettingsContactsController::class, 'edit'])->name('settings.contacts.edit');
    Route::put('/settings/contacts', [SettingsContactsController::class, 'update'])->name('settings.contacts.update');
    Route::get('/settings/files', [SettingsFilesController::class, 'edit'])->name('settings.files.edit');
    Route::put('/settings/files', [SettingsFilesController::class, 'update'])->name('settings.files.update');

    Route::get('/settings/paperless', ClientOnlyController::class)->name('settings.paperless.edit');
    Route::put('/settings/paperless', ClientOnlyController::class)->name('settings.paperless.update');
    Route::post('/settings/paperless/test', ClientOnlyController::class)->middleware('throttle:20,1')->name('settings.paperless.test');
    Route::post('/settings/paperless/sync', ClientOnlyController::class)->middleware('throttle:20,1')->name('settings.paperless.sync');

    // Non-personal, workspace-wide settings — restricted to users with the admin
    // role (see User::managesGlobalSettings / the manage-global-settings gate).
    Route::middleware('can:manage-global-settings')->group(function (): void {
        // Workspace-wide file limits (quota, max upload, orphan grace). The
        // per-user version-keep count stays on settings.files.edit (profile hub).
        Route::get('/settings/files/limits', [SettingsFilesController::class, 'limits'])->name('settings.files.limits');
        Route::put('/settings/files/limits', [SettingsFilesController::class, 'limitsUpdate'])->name('settings.files.limits.update');

        Route::get('/settings/system', [SystemController::class, 'edit'])->name('settings.system.edit');
        Route::post('/settings/system/errors/{error}/resolve', [SystemController::class, 'resolveError'])->name('settings.system.errors.resolve');

        // Security log: filterable audit trail + CSV/JSON export (admin only).
        Route::get('/settings/security-log', [SecurityLogController::class, 'index'])->name('settings.security-log');

        // User management: list, create, edit role + per-user limits, reset, delete.
        Route::get('/settings/users', [SettingsUsersController::class, 'index'])->middleware('password.confirm')->name('settings.users');
        Route::post('/settings/users', [SettingsUsersController::class, 'store'])->middleware('password.confirm')->name('settings.users.store');
        Route::put('/settings/users/{user}', [SettingsUsersController::class, 'update'])->middleware('password.confirm')->name('settings.users.update');
        Route::post('/settings/users/{user}/reset-password', [SettingsUsersController::class, 'resetPassword'])->middleware(['throttle:10,1', 'password.confirm'])->name('settings.users.reset');
        Route::post('/settings/users/{user}/reset-2fa', [SettingsUsersController::class, 'resetTwoFactor'])->middleware('password.confirm')->name('settings.users.reset2fa');
        Route::post('/settings/users/{user}/invite-link', [InviteLinkController::class, 'create'])->middleware(['throttle:20,1', 'password.confirm'])->name('settings.users.invite');
        Route::get('/settings/users/{user}/avatar', ClientOnlyController::class)->name('settings.users.avatar');
        Route::delete('/settings/users/{user}', [SettingsUsersController::class, 'destroy'])->middleware('password.confirm')->name('settings.users.destroy');
        Route::post('/settings/registration', [SettingsUsersController::class, 'registration'])->name('settings.registration');

        // Group management: reusable limit templates + shareable flag.
        Route::get('/settings/groups', [SettingsGroupsController::class, 'index'])->name('settings.groups');
        Route::post('/settings/groups', [SettingsGroupsController::class, 'store'])->name('settings.groups.store');
        Route::put('/settings/groups/{group}', [SettingsGroupsController::class, 'update'])->name('settings.groups.update');
        Route::delete('/settings/groups/{group}', [SettingsGroupsController::class, 'destroy'])->name('settings.groups.destroy');

        // Vault lock policy (trusted-device days + public-computer idle timeout).
        Route::get('/settings/security', [SettingsSecurityController::class, 'edit'])->name('settings.security.edit');
        Route::put('/settings/security', [SettingsSecurityController::class, 'update'])->name('settings.security.update');

        // Notification channels (mail / NTFY / webhook).
        Route::get('/settings/notifications', [SettingsNotificationsController::class, 'edit'])->name('settings.notifications.edit');
        Route::put('/settings/notifications', [SettingsNotificationsController::class, 'update'])->name('settings.notifications.update');
        Route::post('/settings/notifications/test', [SettingsNotificationsController::class, 'test'])->middleware('throttle:60,1')->name('settings.notifications.test');

        // Backup destinations, jobs and run history.
        Route::get('/settings/backup', [SettingsBackupController::class, 'index'])->name('settings.backup.index');
        Route::post('/settings/backup/destinations', [SettingsBackupController::class, 'storeDestination'])->name('settings.backup.destinations.store');
        Route::match(['post', 'put'], '/settings/backup/destinations/test', [SettingsBackupController::class, 'testDestination'])->middleware('throttle:20,1')->name('settings.backup.destinations.test');
        Route::put('/settings/backup/destinations/{destination}', [SettingsBackupController::class, 'updateDestination'])->name('settings.backup.destinations.update');
        Route::delete('/settings/backup/destinations/{destination}', [SettingsBackupController::class, 'destroyDestination'])->name('settings.backup.destinations.destroy');
        Route::post('/settings/backup/jobs', [SettingsBackupController::class, 'storeJob'])->name('settings.backup.jobs.store');
        Route::put('/settings/backup/jobs/{job}', [SettingsBackupController::class, 'updateJob'])->name('settings.backup.jobs.update');
        Route::delete('/settings/backup/jobs/{job}', [SettingsBackupController::class, 'destroyJob'])->name('settings.backup.jobs.destroy');
        Route::post('/settings/backup/jobs/{job}/run', [SettingsBackupController::class, 'runNow'])->name('settings.backup.jobs.run');
        Route::get('/settings/backup/runs', [SettingsBackupController::class, 'runs'])->name('settings.backup.runs');
        Route::get('/settings/backup/runs/{run}/download', [SettingsBackupController::class, 'downloadRun'])->name('settings.backup.runs.download');
        Route::post('/settings/backup/runs/{run}/decrypt', [SettingsBackupController::class, 'decryptRun'])->middleware('throttle:10,1')->name('settings.backup.runs.decrypt');
        Route::post('/settings/backup/runs/{run}/verify', [SettingsBackupController::class, 'verifyRun'])->middleware('throttle:10,1')->name('settings.backup.runs.verify');
        Route::post('/settings/backup/runs/{run}/cancel', [SettingsBackupController::class, 'cancelRun'])->name('settings.backup.runs.cancel');
    });

    // POST /logout is owned by Fortify (AuthenticatedSessionController@destroy).

    // Zero-knowledge gallery: the client holds all keys and renders entirely
    // from the sealed index + decrypted blobs. The server ships only the shell
    // here; upload/process/blob/store live in the dedicated routes below.
    Route::get('/gallery', [GalleryController::class, 'index'])->middleware('module:gallery')->name('gallery.index');

    // Separate key writes and bulk media traffic. Without a prefix Laravel
    // charges every throttled route to the same authenticated user counter.
    // Zero-knowledge encryption vault (Files): the server only stores ciphertext
    // and KDF params — never the passphrase, recovery code or vault key.
    Route::get('/vault', [VaultController::class, 'show'])->name('vault.show');
    Route::post('/vault', [VaultController::class, 'store'])->middleware('throttle:60,1,vault-write:')->name('vault.store');
    Route::put('/vault', [VaultController::class, 'rotate'])->middleware(['throttle:10,1,vault-rotate:', RequireCurrentPassword::class])->name('vault.rotate');

    // Files: the whole directory tree (names, folders, tags, notes, trash flags,
    // version history) lives in the sealed opaque store; the server only handles
    // the opaque content blobs below (store/stream ciphertext + a quota ledger).
    Route::get('/files', [FileController::class, 'index'])->middleware('module:files')->name('files.index');
    Route::get('/files/usage', [FileController::class, 'usage'])->name('files.usage');
    // Store v3 (§4.2/A10b): sealed files index (own sharded store, out of the monolith).
    Route::get('/files/store', [FilesStoreController::class, 'show'])->middleware('module:files')->name('files.store.show');
    Route::put('/files/store', [FilesStoreController::class, 'save'])->middleware(['throttle:600,1,media-600:', 'module:files'])->name('files.store.save');
    // Reclaim blobs the (sealed) manifest no longer references — the client sends
    // its live blob set; owner-scoped, grace-gated pruning of the quota ledger.
    Route::post('/files/blobs/reconcile', [FileController::class, 'reconcile'])->middleware('throttle:600,1,media-600:')->name('files.blobs.reconcile');
    // Throttled to blunt a large-body upload flood (disk-fill / worker-hold),
    // while staying generous enough for a normal batch upload.
    Route::post('/files/upload', [FileController::class, 'upload'])
        ->middleware('throttle:1200,1,media-1200:')->name('files.upload');
    Route::post('/files/upload/init', [FileController::class, 'chunkInit'])->middleware(['module:files', 'throttle:600,1,media-600:'])->name('files.upload.init');
    Route::post('/files/upload/part', [FileController::class, 'chunkPart'])->middleware(['module:files', 'throttle:6000,1,media-6000:'])->name('files.upload.part');
    Route::post('/files/upload/complete', [FileController::class, 'chunkComplete'])->middleware(['module:files', 'throttle:600,1,media-600:'])->name('files.upload.complete');
    Route::post('/files/upload/abort', [FileController::class, 'chunkAbort'])->middleware(['module:files', 'throttle:600,1,media-600:'])->name('files.upload.abort');
    // Encrypted bytes stream back verbatim; the browser decrypts them. Version
    // history is manifest-side, so a version download is just a raw blob fetch.
    Route::get('/files/raw/{blob}', [FileController::class, 'raw'])->middleware('throttle:3000,1,media-3000:')->name('files.raw');
    Route::post('/files/raw-batch', [FileController::class, 'rawBatch'])->middleware('throttle:3000,1,media-3000:')->name('files.raw-batch');

    // Notes sharded store (merge-safety spec §3b): sealed root + record-shard blobs.
    Route::get('/notes/store', [NotesStoreController::class, 'show'])->middleware('module:notes')->name('notes.store.show');
    Route::put('/notes/store', [NotesStoreController::class, 'save'])->middleware(['throttle:600,1', 'module:notes'])->name('notes.store.save');
    Route::post('/notes/upload', [NoteBlobController::class, 'upload'])->middleware('throttle:1200,1')->name('notes.upload');
    Route::get('/notes/raw/{blob}', [NoteBlobController::class, 'raw'])->middleware('throttle:3000,1')->name('notes.raw');
    Route::post('/notes/raw-batch', [NoteBlobController::class, 'rawBatch'])->middleware('throttle:3000,1')->name('notes.raw-batch');
    Route::post('/notes/blobs/reconcile', [NoteBlobController::class, 'reconcile'])->middleware('throttle:600,1')->name('notes.blobs.reconcile');

    Route::get('/invoices/store', [InvoicesStoreController::class, 'show'])->middleware('module:finance')->name('invoices.store.show');
    Route::put('/invoices/store', [InvoicesStoreController::class, 'save'])->middleware(['throttle:600,1,media-600:', 'module:finance'])->name('invoices.store.save');
    Route::post('/invoices/upload', [InvoiceBlobController::class, 'upload'])->middleware('throttle:1200,1,media-1200:')->name('invoices.upload');
    Route::get('/invoices/raw/{blob}', [InvoiceBlobController::class, 'raw'])->middleware('throttle:3000,1,media-3000:')->name('invoices.raw');
    Route::post('/invoices/raw-batch', [InvoiceBlobController::class, 'rawBatch'])->middleware('throttle:3000,1,media-3000:')->name('invoices.raw-batch');
    Route::post('/invoices/send', ClientOnlyController::class)->middleware(['throttle:30,1', 'module:finance'])->name('invoices.send');
    Route::post('/invoices/mail-test', ClientOnlyController::class)->middleware(['throttle:6,1', 'module:finance'])->name('invoices.mail-test');
    Route::post('/invoices/blobs/reconcile', [InvoiceBlobController::class, 'reconcile'])->middleware('throttle:600,1,media-600:')->name('invoices.blobs.reconcile');

    // Client-sealed mail archive.
    Route::get('/mail/raw/{blob}', [MailBlobController::class, 'raw'])->middleware(['throttle:3000,1', 'module:mail'])->name('mail.raw');

    Route::view('/mail', 'mail.index')->middleware('module:mail')->name('mail.index');
    Route::post('/mail/messages', [MailBlobController::class, 'import'])->middleware(['throttle:120,1', 'module:mail'])->name('mail.messages.import');
    Route::get('/mail/messages', [MailMessageController::class, 'index'])->middleware(['throttle:1200,1', 'module:mail'])->name('mail.messages.index');
    Route::post('/mail/messages/trash', [MailTrashController::class, 'trash'])->middleware(['throttle:60,1', 'module:mail'])->name('mail.messages.trash');
    Route::post('/mail/messages/restore', [MailTrashController::class, 'restore'])->middleware(['throttle:60,1', 'module:mail'])->name('mail.messages.restore');
    Route::post('/mail/messages/{message}/envelope', MailEnvelopeController::class)->middleware(['throttle:6000,1', 'module:mail'])->name('mail.messages.envelope');

    // Passwords sharded store (merge-safety spec §3b): sealed root + record-shard blobs.
    Route::get('/passwords/store', [PasswordsStoreController::class, 'show'])->middleware('module:passwords')->name('passwords.store.show');
    Route::put('/passwords/store', [PasswordsStoreController::class, 'save'])->middleware(['throttle:600,1', 'module:passwords'])->name('passwords.store.save');
    Route::post('/passwords/upload', [PasswordBlobController::class, 'upload'])->middleware('throttle:1200,1')->name('passwords.upload');
    Route::get('/passwords/raw/{blob}', [PasswordBlobController::class, 'raw'])->middleware('throttle:3000,1')->name('passwords.raw');
    Route::post('/passwords/raw-batch', [PasswordBlobController::class, 'rawBatch'])->middleware('throttle:3000,1')->name('passwords.raw-batch');
    Route::post('/passwords/blobs/reconcile', [PasswordBlobController::class, 'reconcile'])->middleware('throttle:600,1')->name('passwords.blobs.reconcile');
    // Generous limit: emptying a large trash frees hundreds of blobs at once, and
    // each delete is owner-scoped, idempotent and cheap (unlink + ledger row).
    Route::delete('/files/blob/{blob}', [FileController::class, 'deleteBlob'])->middleware('throttle:3000,1,media-3000:')->name('files.blob.destroy');

    // Public share links for a file or a whole folder subtree. Like the gallery
    // shares, the client seals the manifest (file list + per-blob keys re-wrapped
    // under the link's fragment key) before it arrives — ciphertext + access
    // controls only. Served publicly via the shared /s/{token} routes.
    Route::post('/files/shares', [FileShareController::class, 'store'])->middleware('throttle:60,1')->name('files.shares.store');
    Route::get('/files/shares/{token}', [FileShareController::class, 'version'])->middleware('throttle:60,1')->name('files.shares.version');
    Route::put('/files/shares/{token}', [FileShareController::class, 'update'])->middleware('throttle:60,1')->name('files.shares.update');
    Route::delete('/files/shares/{token}', [FileShareController::class, 'destroy'])->middleware('throttle:60,1')->name('files.shares.destroy');

    // Per-module sealed stores (Store v3 split): one opaque row per module.
    Route::get('/store/{module}', [ModuleStoreController::class, 'show'])->whereAlpha('module')->middleware('module')->name('module-store.show');
    Route::put('/store/{module}', [ModuleStoreController::class, 'save'])->whereAlpha('module')->middleware('throttle:1200,1')->middleware('module')->name('module-store.save');

    // Sealed-root history (recovery net): list retained previous versions + fetch one
    // to re-merge a dropped record. Read-only, owner-scoped, same module gate.
    Route::get('/store/{module}/history', [ModuleStoreController::class, 'history'])->whereAlpha('module')->middleware('module')->name('module-store.history');
    Route::get('/store/{module}/history/{version}', [ModuleStoreController::class, 'historyVersion'])->whereAlpha('module')->whereNumber('version')->middleware('module')->name('module-store.history.version');
    Route::get('/files/store/history', [FilesStoreController::class, 'history'])->middleware('module:files')->name('files.store.history');
    Route::get('/files/store/history/{version}', [FilesStoreController::class, 'historyVersion'])->whereNumber('version')->middleware('module:files')->name('files.store.history.version');
    Route::get('/gallery/store/history', [GalleryStoreController::class, 'history'])->middleware('module:gallery')->name('gallery.store.history');
    Route::get('/gallery/store/history/{version}', [GalleryStoreController::class, 'historyVersion'])->whereNumber('version')->middleware('module:gallery')->name('gallery.store.history.version');
    Route::get('/notes/store/history', [NotesStoreController::class, 'history'])->middleware('module:notes')->name('notes.store.history');
    Route::get('/notes/store/history/{version}', [NotesStoreController::class, 'historyVersion'])->whereNumber('version')->middleware('module:notes')->name('notes.store.history.version');
    Route::get('/passwords/store/history', [PasswordsStoreController::class, 'history'])->middleware('module:passwords')->name('passwords.store.history');
    Route::get('/passwords/store/history/{version}', [PasswordsStoreController::class, 'historyVersion'])->whereNumber('version')->middleware('module:passwords')->name('passwords.store.history.version');
    Route::get('/invoices/store/history', [InvoicesStoreController::class, 'history'])->middleware('module:finance')->name('invoices.store.history');
    Route::get('/invoices/store/history/{version}', [InvoicesStoreController::class, 'historyVersion'])->whereNumber('version')->middleware('module:finance')->name('invoices.store.history.version');

    // Opaque zero-knowledge gallery index (photo/album/people structure sealed).
    Route::get('/gallery/store', [GalleryStoreController::class, 'show'])->middleware('module:gallery')->name('gallery.store.show');
    Route::put('/gallery/store', [GalleryStoreController::class, 'save'])->middleware(['throttle:1200,1,media-1200:', 'module:gallery'])->name('gallery.store.save');
    // Public share links for an album: the client seals the share manifest (photo
    // list + per-blob keys re-wrapped under the link's fragment key) before it
    // arrives, so these only ever carry ciphertext + coarse access controls.
    Route::post('/gallery/shares', [GalleryShareController::class, 'store'])->middleware('throttle:60,1')->name('gallery.shares.store');
    Route::get('/gallery/shares/{token}', [GalleryShareController::class, 'version'])->middleware('throttle:60,1')->name('gallery.shares.version');
    Route::put('/gallery/shares/{token}', [GalleryShareController::class, 'update'])->middleware('throttle:60,1')->name('gallery.shares.update');
    Route::delete('/gallery/shares/{token}', [GalleryShareController::class, 'destroy'])->middleware('throttle:60,1')->name('gallery.shares.destroy');
    Route::post('/gallery/process', ClientOnlyController::class)->middleware('module:gallery', 'throttle:1200,1')->name('gallery.process');
    Route::post('/gallery/analyze', ClientOnlyController::class)->middleware('module:gallery', 'throttle:1200,1')->name('gallery.analyze');
    Route::post('/gallery/embed-text', ClientOnlyController::class)->middleware('module:gallery', 'throttle:300,1')->name('gallery.embed-text');
    Route::get('/gallery/geocode', ClientOnlyController::class)->middleware('module:gallery', 'throttle:60,1')->name('gallery.geocode');

    // Opaque zero-knowledge gallery content blobs (ciphertext bytes only).
    Route::get('/gallery/usage', [GalleryBlobController::class, 'usage'])->name('gallery.usage');
    Route::post('/gallery/blobs/reconcile', [GalleryBlobController::class, 'reconcile'])->middleware('throttle:600,1,media-600:')->name('gallery.blobs.reconcile');
    Route::post('/gallery/upload', [GalleryBlobController::class, 'upload'])->middleware('throttle:1200,1,media-1200:')->name('gallery.upload');
    Route::post('/gallery/upload/init', [GalleryBlobController::class, 'chunkInit'])->middleware(['module:gallery', 'throttle:600,1,media-600:'])->name('gallery.upload.init');
    Route::post('/gallery/upload/part', [GalleryBlobController::class, 'chunkPart'])->middleware(['module:gallery', 'throttle:6000,1,media-6000:'])->name('gallery.upload.part');
    Route::post('/gallery/upload/complete', [GalleryBlobController::class, 'chunkComplete'])->middleware(['module:gallery', 'throttle:600,1,media-600:'])->name('gallery.upload.complete');
    Route::post('/gallery/upload/abort', [GalleryBlobController::class, 'chunkAbort'])->middleware(['module:gallery', 'throttle:600,1,media-600:'])->name('gallery.upload.abort');
    Route::get('/gallery/raw/{blob}', [GalleryBlobController::class, 'raw'])->middleware('throttle:3000,1,media-3000:')->name('gallery.raw');
    Route::post('/gallery/raw-batch', [GalleryBlobController::class, 'rawBatch'])->middleware('throttle:3000,1,media-3000:')->name('gallery.raw-batch');
    // Generous limit: emptying a large trash frees hundreds of blobs at once, and
    // each delete is owner-scoped, idempotent and cheap (unlink + ledger row).
    Route::delete('/gallery/blob/{blob}', [GalleryBlobController::class, 'deleteBlob'])->middleware('throttle:3000,1,media-3000:')->name('gallery.blob.destroy');

    // Notes live entirely in the zero-knowledge store now; only the page shell
    // remains here (all data flows through GET/PUT /store).
    Route::view('/notes', 'notes.index')->middleware('module:notes')->name('notes.index');
    // To-dos: zero-knowledge, living entirely in the opaque store manifest.
    Route::view('/todos', 'todos.index')->middleware('module:todos')->name('todos.index');
    // Bookmarks: zero-knowledge, driven client-side from the opaque manifest.
    Route::view('/bookmarks', 'bookmarks.index')->middleware('module:bookmarks')->name('bookmarks.index');
    // Passwords: zero-knowledge password manager, records in the opaque /store
    // manifest (six item types, per-item version history, client-side TOTP/QR).
    Route::view('/passwords', 'passwords.index')->middleware('module:passwords')->name('passwords.index');
    Route::get('/passwords/icon', ClientOnlyController::class)->middleware('throttle:1200,1')->name('passwords.icon');
    Route::get('/passwords/breach', ClientOnlyController::class)->middleware('throttle:300,1')->name('passwords.breach');
    // Public 2fa.directory dataset (server-cached; leaks nothing about the vault):
    // domains that support app 2FA, so the client can hint where to add a code.
    Route::get('/passwords/tfa-directory', [TwoFactorDirectoryController::class, 'index'])->middleware('throttle:120,1')->name('passwords.tfa');
    // Health: zero-knowledge, records (measurements + profile) in the opaque /store manifest.
    Route::view('/health', 'health.index')->middleware('module:health')->name('health.index');
    // Calendar: zero-knowledge, calendars + events in the opaque /store manifest.
    Route::view('/calendar', 'calendar.index')->middleware('module:calendar')->name('calendar.index');
    Route::get('/calendar/geocode', ClientOnlyController::class)->middleware('module:calendar', 'throttle:60,1')->name('calendar.geocode');
    // Opaque reminder registration (client PUTs upcoming fire timestamps only).
    Route::put('/calendar/reminders', [CalendarReminderController::class, 'update'])->middleware('module:calendar', 'throttle:60,1')->name('calendar.reminders');
    Route::get('/calendar/ics-fetch', ClientOnlyController::class)->middleware('module:calendar', 'throttle:30,1')->name('calendar.ics-fetch');
    // The company profile is a separate sealed manifest.
    Route::view('/finance', 'invoices.index')->middleware('module:finance')->name('finance.index');
    Route::redirect('/invoices', '/finance'); // old bookmarks
    Route::get('/settings/company', [SettingsCompanyController::class, 'edit'])->name('settings.company.edit');
    Route::put('/settings/company', ClientOnlyController::class)->name('settings.company.update');
    Route::get('/settings/company/logo', ClientOnlyController::class)->name('settings.company.logo');
    // Contacts: zero-knowledge, records in the opaque /store manifest; only the
    // optional avatar images are opaque content blobs (contacts/{blob}).
    Route::view('/contacts', 'contacts.index')->middleware('module:contacts')->name('contacts.index');
    // Sharded contacts index store (Store v3 §3b): sealed shard-pointer root + history.
    Route::get('/contacts/store', [ContactsStoreController::class, 'show'])->middleware('module:contacts')->name('contacts.store.show');
    Route::put('/contacts/store', [ContactsStoreController::class, 'save'])->middleware(['throttle:120,1', 'module:contacts'])->name('contacts.store.save');
    Route::get('/contacts/store/history', [ContactsStoreController::class, 'history'])->middleware('module:contacts')->name('contacts.store.history');
    Route::get('/contacts/store/history/{version}', [ContactsStoreController::class, 'historyVersion'])->whereNumber('version')->middleware('module:contacts')->name('contacts.store.history.version');
    Route::get('/contacts/usage', [ContactBlobController::class, 'usage'])->name('contacts.usage');
    Route::post('/contacts/blobs/reconcile', [ContactBlobController::class, 'reconcile'])->middleware('throttle:600,1')->name('contacts.blobs.reconcile');
    Route::post('/contacts/upload', [ContactBlobController::class, 'upload'])->middleware('throttle:600,1')->name('contacts.upload');
    Route::post('/contacts/raw-batch', [ContactBlobController::class, 'rawBatch'])->middleware('throttle:600,1')->name('contacts.raw-batch');
    Route::get('/contacts/raw/{blob}', [ContactBlobController::class, 'raw'])->middleware('throttle:600,1')->name('contacts.raw');
    Route::delete('/contacts/blob/{blob}', [ContactBlobController::class, 'deleteBlob'])->middleware('throttle:3000,1')->name('contacts.blob.destroy');
    Route::post('/contacts/notify', ClientOnlyController::class)->middleware('throttle:60,1')->name('contacts.notify');
    // Explore (map/GPS): the records (tracks, couplings, tolerances) live in the
    // opaque `explore` module store (GET/PUT /store/explore); only the optional
    // raw track files are opaque content blobs (explore/{blob}). Same
    // controller-reuse, owner-scoped, zero-knowledge as the contacts blobs.
    Route::get('/explore', ExploreController::class)->middleware('module:explore')->name('explore');
    Route::get('/explore/usage', [ExploreBlobController::class, 'usage'])->name('explore.usage');
    Route::post('/explore/blobs/reconcile', [ExploreBlobController::class, 'reconcile'])->middleware('throttle:600,1')->name('explore.blobs.reconcile');
    Route::post('/explore/upload', [ExploreBlobController::class, 'upload'])->middleware('throttle:600,1')->name('explore.upload');
    Route::get('/explore/raw/{blob}', [ExploreBlobController::class, 'raw'])->middleware('throttle:600,1')->name('explore.raw');
    Route::delete('/explore/blob/{blob}', [ExploreBlobController::class, 'deleteBlob'])->middleware('throttle:3000,1')->name('explore.blob.destroy');
    Route::get('/maps/route', ClientOnlyController::class)->middleware('throttle:180,1')->name('maps.route');
    Route::get('/maps/resolve', ClientOnlyController::class)->middleware('throttle:30,1')->name('maps.resolve');
    Route::get('/paperless/terms', ClientOnlyController::class)->name('paperless.terms');
    Route::post('/paperless/terms', ClientOnlyController::class)->name('paperless.terms.create');
    Route::post('/paperless/documents', ClientOnlyController::class)->name('paperless.documents');

    // -----------------------------------------------------------------------
    // Shared password-Tresor API (zero-knowledge vault sharing).
    //
    // Identity keypair: write-once publish so the owner can later receive
    // wrapped vault keys from vault managers. The server only stores the public
    // half + the client-wrapped secret key (ciphertext at rest).
    //
    // Vault lifecycle: create → sealed store at v0 + active manager membership;
    // resolve-recipient → manage-gated public-key lookup (rate-limited);
    // members: pending invite → accept → active; manager can update role or
    // remove member.
    //
    // The vault store uses the same optimistic-concurrency protocol as the
    // personal store (GET/PUT returns {sealed_manifest, version}).
    // -----------------------------------------------------------------------

    // Identity keypair (write-once, idempotent re-publish of same key).
    Route::get('/vaults/keys', [UserKeyController::class, 'show'])
        ->middleware('throttle:1200,1')
        ->name('user.keys.show');
    Route::put('/vaults/keys', [UserKeyController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('user.keys.store');

    // Vault container management.
    Route::get('/vaults', [SharedVaultController::class, 'index'])->name('vaults.index');
    Route::post('/vaults', [SharedVaultController::class, 'store'])
        ->middleware('throttle:60,1')
        ->name('vaults.store');

    // Per-vault sealed manifest store (optimistic-lock read/write).
    Route::get('/vaults/{vault}/store', [SharedVaultStoreController::class, 'show'])
        ->name('vaults.storeShow');
    Route::put('/vaults/{vault}/store', [SharedVaultStoreController::class, 'save'])
        ->middleware('throttle:600,1')
        ->name('vaults.storeSave');

    // Manage-gated recipient key lookup (rate-limited per-user).
    Route::post('/vaults/{vault}/resolve-recipient', [SharedVaultController::class, 'resolveRecipient'])
        ->middleware('throttle:pubkey-lookup')
        ->name('vaults.resolveRecipient');

    // Membership management.
    Route::post('/vaults/{vault}/members', [SharedVaultMemberController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('vaults.members.store');
    Route::post('/vaults/{vault}/members/{member}/accept', [SharedVaultMemberController::class, 'accept'])
        ->middleware('throttle:30,1')
        ->name('vaults.members.accept');
    Route::patch('/vaults/{vault}/members/{member}', [SharedVaultMemberController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('vaults.members.update');
    Route::delete('/vaults/{vault}/members/{member}', [SharedVaultMemberController::class, 'destroy'])
        ->middleware('throttle:60,1')
        ->name('vaults.members.destroy');

    // Vault member list (manage-gated).
    Route::get('/vaults/{vault}/members', [SharedVaultMemberController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('vaults.members.index');

    // Cryptographic key rotation (atomic member removal + manifest re-seal).
    Route::post('/vaults/{vault}/rotate', [SharedVaultController::class, 'rotate'])
        ->middleware('throttle:30,1')
        ->name('vaults.rotate');

    // Vault deletion (manager only; cascades members + store).
    Route::delete('/vaults/{vault}', [SharedVaultController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->name('vaults.destroy');

    // Shared-folder blob store: member-scoped upload/download/delete/reconcile.
    // Read (view) requires viewer+; mutations (upload/delete/reconcile) require editor+.
    Route::prefix('vaults/{vault}/blobs')->name('vaults.blobs.')->group(function (): void {
        Route::get('/usage', [SharedFolderBlobController::class, 'usage'])->name('usage');
        Route::post('/reconcile', [SharedFolderBlobController::class, 'reconcile'])->middleware('throttle:120,1')->name('reconcile');
        Route::post('/upload', [SharedFolderBlobController::class, 'upload'])->middleware('throttle:1200,1')->name('upload');
        Route::post('/upload/init', [SharedFolderBlobController::class, 'chunkInit'])->middleware(['module:files', 'throttle:600,1'])->name('upload.init');
        Route::post('/upload/part', [SharedFolderBlobController::class, 'chunkPart'])->middleware(['module:files', 'throttle:6000,1'])->name('upload.part');
        Route::post('/upload/complete', [SharedFolderBlobController::class, 'chunkComplete'])->middleware(['module:files', 'throttle:600,1'])->name('upload.complete');
        Route::post('/upload/abort', [SharedFolderBlobController::class, 'chunkAbort'])->middleware(['module:files', 'throttle:600,1'])->name('upload.abort');
        Route::get('/raw/{blob}', [SharedFolderBlobController::class, 'raw'])->middleware('throttle:3000,1')->name('raw');
        Route::delete('/{blob}', [SharedFolderBlobController::class, 'deleteBlob'])->middleware('throttle:3000,1')->name('destroy');
    });
});
