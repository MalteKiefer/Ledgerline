<?php

use App\Jobs\CloudHeartbeat;
use App\Jobs\VerifyBackups;
use App\Models\PublicShare;
use App\Models\SharedVaultOwnershipOffer;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (laravel_cloud() && app()->isProduction()) {
    Schedule::call(CloudHeartbeat::dispatchChecks(...))
        ->name('cloud:heartbeat')->everyMinute()->onOneServer()->withoutOverlapping(3);
}

// Check every minute which backup jobs are due (per their own cron) and
// dispatch them. Requires the system scheduler (`php artisan schedule:run`).
Schedule::command('backups:run-due')->everyMinute()->onOneServer()->withoutOverlapping();

// Fire due calendar reminders (opaque timestamps → generic push). Every minute.
Schedule::command('calendar:dispatch-reminders')
    ->everyMinute()
    ->onOneServer()->withoutOverlapping();

// Reclaim stored file/gallery bytes on disk with no ownership record (leaked/
// aborted uploads, or bytes orphaned by an interrupted erasure). The client
// reconciles manifest-unreferenced blobs on its own; this is the crash net.
Schedule::command('account-transfer:expire')->everyFiveMinutes()->onOneServer()->withoutOverlapping();
Schedule::command('files:sweep-orphans')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('notes:sweep-orphans')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('passwords:sweep-orphans')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('invoices:sweep-orphans')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('mail:sweep-orphans')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('mail-logs:prune')->dailyAt('00:35')->onOneServer()->withoutOverlapping();
Schedule::command('gallery:sweep-orphans')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('contacts:sweep-orphans')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('explore:sweep-orphans')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('shared-folders:sweep-orphans')->daily()->onOneServer()->withoutOverlapping();

Schedule::command('blobs:sweep-multipart')->dailyAt('02:20')->onOneServer()->withoutOverlapping();

// Refresh EUR exchange rates once a day for the finance amount suggestions (no user data).
Schedule::command('finance:fetch-fx')->dailyAt('03:15')->onOneServer()->withoutOverlapping();

// Drop expired/consumed QR device-pairing rows (short-lived, single-use).
Schedule::command('device-pairings:prune')->hourly()->onOneServer()->withoutOverlapping();

// Revoke idle + wipe-flagged device bearer tokens (idle + offline-wipe backstop).
Schedule::command('devices:prune-tokens')->daily()->onOneServer()->withoutOverlapping();

// Alert the configured channels about new recorded server errors.
Schedule::command('ops:alert-errors')->hourly()->onOneServer()->withoutOverlapping();

// Record a daily per-module storage snapshot for the System page trend.
Schedule::command('ops:snapshot-storage')->dailyAt('00:10')->onOneServer()->withoutOverlapping();

// Enforce retention on the append-only security audit log.
Schedule::command('audit:prune')->dailyAt('00:20')->onOneServer()->withoutOverlapping();

// Scan the root_write trail for ciphertext size decreases (silent data-loss signal)
// and record them as store.size_regression audit events for review.
Schedule::command('store:anomaly-scan')->dailyAt('00:40')->onOneServer()->withoutOverlapping();

// Enforce the (shorter) retention on the high-volume device access trail.
Schedule::command('device-access-log:prune')->dailyAt('00:25')->onOneServer()->withoutOverlapping();

// Enforce retention on the blob/shard forensic trail (data-loss post-mortem record).
Schedule::command('blob-audit:prune')->dailyAt('00:28')->onOneServer()->withoutOverlapping();

// Verify the latest successful backup restores, and alert on staleness/failure.
Schedule::job(VerifyBackups::class)->name('backups:verify')->dailyAt('04:30')->onOneServer();

// Drop expired public share links (the sealed manifest + blob allow-list) so an
// expired link stops resolving and stops pinning its rows. The blobs themselves
// stay owned by the user; only the share record is removed.
Schedule::call(function (): void {
    PublicShare::whereNotNull('expires_at')->where('expires_at', '<', now())->delete();
})->hourly()->name('prune-expired-shares')->onOneServer()->withoutOverlapping();

Schedule::command('model:prune', ['--model' => SharedVaultOwnershipOffer::class])->hourly()->onOneServer()->withoutOverlapping();
