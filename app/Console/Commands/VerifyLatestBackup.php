<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AppSettings;
use App\Models\BackupJob;
use App\Services\Backup\BackupVerifier;
use App\Services\Notifications\ChannelNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Periodic backup assurance: verify the latest successful run of every job is
 * actually restorable, and flag staleness (no recent successful backup). Alerts
 * the configured channels on any failure so a silently-broken backup surfaces
 * before it is needed. Runs daily.
 */
class VerifyLatestBackup extends Command
{
    protected $signature = 'backups:verify {--require-full : Require a complete encrypted archive batch from an active job}';

    protected $description = 'Verify the latest backup restores and alert on failure or staleness';

    public function handle(BackupVerifier $verifier, ChannelNotifier $notifier): int
    {
        $failures = [];

        $jobs = BackupJob::all();
        $complete = false;
        foreach ($jobs as $job) {
            if ($job->enabled && ($stale = $this->stalenessMessage($job)) !== null) {
                $failures[] = 'Backup #'.$job->id.': '.$stale;
            }
            $latest = $job->runs()->where('status', '!=', 'running')->latest('id')->first();
            if ($latest === null) {
                continue;
            }

            $runs = [$latest];
            if ($job->source === 'all') {
                if ($latest->batch_id === null) {
                    $failures[] = 'Backup #'.$job->id.': run a new complete backup before verification.';

                    continue;
                }
                $batch = $job->runs()->where('batch_id', $latest->batch_id)->get();
                if ($batch->count() !== count(BackupJob::SOURCES)
                    || array_diff(BackupJob::SOURCES, $batch->pluck('source')->filter(static fn (mixed $source): bool => is_string($source))->all()) !== []) {
                    $failures[] = 'Backup #'.$job->id.': incomplete backup batch.';
                }
                $runs = $batch->all();
                if ($job->enabled && $job->mode === 'archive' && $job->encrypt && $runs !== []
                    && $batch->every(static fn ($run): bool => str_ends_with($run->filename ?? '', '.enc'))) {
                    $complete = true;
                }
            }
            foreach ($runs as $run) {
                $result = $verifier->verify($run, $job->effectivePassphrase());
                if (! $result['ok']) {
                    $failures[] = 'Backup #'.$job->id.' ('.($run->source ?? $job->source).'): '.$result['message'];
                }
            }
        }

        if ($this->option('require-full') && ! $complete) {
            $failures[] = 'No complete encrypted archive batch from an enabled job.';
        }
        if ($jobs->isEmpty() && $failures === []) {
            $this->warn(__('settings.backup_verify_none'));

            return self::SUCCESS;
        }
        if ($failures === []) {
            $this->info('Backups verified OK.');

            return self::SUCCESS;
        }

        $body = implode("\n", array_map(static fn (string $f): string => '• '.$f, $failures));
        $this->warn($body);

        $channels = $this->channels();
        if ($channels !== []) {
            $notifier->send(
                $channels,
                __('settings.backup_verify_alert_title'),
                $body,
                ['event' => 'backup', 'priority' => 'high'],
            );
        }

        return self::FAILURE;
    }

    /** A staleness message when the newest successful backup is too old, else null. */
    private function stalenessMessage(BackupJob $job): ?string
    {
        $staleHours = config('ops.backup_stale_hours', 48);
        $hours = is_numeric($staleHours) ? (int) $staleHours : 48;
        if ($hours <= 0) {
            return null;
        }

        $last = $job->runs()->where('status', 'success')->max('finished_at');
        if (! is_string($last) && ! $last instanceof \DateTimeInterface) {
            return __('settings.backup_verify_none');
        }
        $at = Carbon::parse($last);
        if ($at->lt(Carbon::now()->subHours($hours))) {
            return __('settings.backup_verify_stale', ['ago' => $at->diffForHumans()]);
        }

        return null;
    }

    /**
     * Globally enabled notification channels.
     *
     * @return list<string>
     */
    private function channels(): array
    {
        $s = AppSettings::current();

        return array_values(array_filter([
            $s->ntfy_enabled ? 'ntfy' : null,
            $s->webhook_enabled ? 'webhook' : null,
            $s->mail_enabled ? 'mail' : null,
        ]));
    }
}
