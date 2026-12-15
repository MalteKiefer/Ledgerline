<?php

declare(strict_types=1);

namespace App\Models;

use Cron\CronExpression;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One scheduled backup task: a source, a destination, a cron schedule, how many
 * versions to keep, optional archive encryption and a notification channel.
 *
 * @property Carbon|null $last_run_at
 * @property Carbon|null $mirror_cursor
 * @property Carbon|null $last_full_mirror_at
 * @property array<string, array{target:string, full:string, cursor:?string, inventory?:string}>|null $mirror_checkpoints
 * @property list<string>|null $notify_channels
 */
#[Fillable([
    'name', 'source', 'mode', 'backup_destination_id', 'cron', 'retention',
    'encrypt', 'passphrase', 'notify_channels', 'enabled',
])]
class BackupJob extends Model
{
    // Every blob prefix needs its own source or its ciphertext is not backed up.
    // Keep in lockstep with App\Support\BlobRegistry::modules() (files + gallery
    // + the sharded/attachment modules) plus the always-present database dump.
    public const SOURCES = ['database', 'files', 'gallery', 'notes', 'passwords', 'invoices', 'mail', 'contacts', 'explore', 'shared-folders'];

    /** Backup mode for the file-based sources (database is always a full dump). */
    public const MODES = ['mirror', 'archive'];

    /** Notification channels a job may fire on completion (any combination). */
    public const NOTIFY_CHANNELS = ['desktop', 'mail', 'ntfy', 'webhook'];

    protected function casts(): array
    {
        return [
            'retention' => 'integer',
            'encrypt' => 'boolean',
            'passphrase' => 'encrypted',
            'enabled' => 'boolean',
            'notify_channels' => 'array',
            'last_run_at' => 'datetime',
            'mirror_cursor' => 'datetime',
            'mirror_checkpoints' => 'array',
            'last_full_mirror_at' => 'datetime',
        ];
    }

    /**
     * The passphrase actually used to encrypt this job's archives: the
     * environment-provided one (config/backup.php → BACKUP_PASSPHRASE) wins so the
     * key can live outside the database that gets dumped into the backups; the
     * per-job DB column is the legacy fallback.
     */
    public function effectivePassphrase(): ?string
    {
        $env = config('backup.passphrase', '');
        $env = is_string($env) ? $env : '';

        return $env !== '' ? $env : ($this->passphrase ?: null);
    }

    /** @return BelongsTo<BackupDestination, $this> */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class, 'backup_destination_id');
    }

    /** @return HasMany<BackupRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(BackupRun::class);
    }

    /** @return list<string> */
    public function completeBatchIds(int $limit): array
    {
        return array_values($this->runs()->whereNotNull('batch_id')
            ->whereIn('source', self::SOURCES)->where('status', 'success')
            ->whereNotNull('finished_at')->whereNotNull('filename')
            ->groupBy('batch_id')->havingRaw('COUNT(DISTINCT source) = ?', [count(self::SOURCES)])
            ->orderByRaw('MAX(id) DESC')->limit($limit)->pluck('batch_id')
            ->filter(static fn (mixed $id): bool => is_string($id))->all());
    }

    /** @return array{at:?Carbon, verified:?Carbon, ok:bool} */
    public function latestComplete(): array
    {
        $runs = $this->runs()->where('status', 'success')->whereNotNull('finished_at');
        if ($this->source === 'all') {
            $runs->whereIn('batch_id', $this->completeBatchIds(1));
        } else {
            $runs->whereNull('batch_id')->where('source', $this->source)->latest('id')->limit(1);
        }
        $set = $runs->get(['finished_at', 'verified_at', 'verify_status']);
        $last = $set->sortByDesc('finished_at')->first();
        $checked = $set->sortByDesc('verified_at')->first();

        return [
            'at' => $last?->finished_at,
            'verified' => $checked?->verified_at,
            'ok' => $last !== null && $set->every(static fn (BackupRun $r): bool => $r->verify_status === 'ok'),
        ];
    }

    /**
     * Aggregate run statistics for this job: counts, success rate, last/average
     * duration, last/total stored size, last run age and next scheduled run.
     *
     * @return array{runs:int, ok:int, failed:int, successRate:?int,
     *     lastStatus:?string, lastRun:?Carbon,
     *     lastDuration:?int, avgDuration:?int, lastBytes:?int, totalBytes:int,
     *     nextRun:?Carbon}
     */
    public function statistics(): array
    {
        $query = $this->runs();
        // Keep the entire history in the database. Only aggregate values and the
        // latest rows travel to PHP regardless of the retained run count.
        $duration = match ($query->getRelated()->getConnection()->getDriverName()) {
            'pgsql' => 'ABS(EXTRACT(EPOCH FROM (finished_at - started_at)))',
            'mysql', 'mariadb' => 'ABS(TIMESTAMPDIFF(SECOND, started_at, finished_at))',
            'sqlsrv' => 'ABS(DATEDIFF_BIG(SECOND, started_at, finished_at))',
            default => 'ABS(unixepoch(finished_at) - unixepoch(started_at))',
        };
        $counts = (clone $query)->toBase()->select('status')
            ->selectRaw('COUNT(*) AS run_count, SUM(bytes) AS total_bytes, AVG('.$duration.') AS avg_duration')
            ->groupBy('status')->get()->keyBy('status');
        $count = (int) $counts->sum(static fn (object $row): int => is_numeric($row->run_count) ? (int) $row->run_count : 0);
        $ok = $counts->get('success');
        $successes = $ok?->run_count;
        $failures = $counts->get('failed')?->run_count;
        $average = $ok?->avg_duration;
        $totalBytes = $ok?->total_bytes;
        $successes = is_numeric($successes) ? (int) $successes : 0;
        $failures = is_numeric($failures) ? (int) $failures : 0;
        $average = is_numeric($average) ? (int) round((float) $average) : null;
        $totalBytes = is_numeric($totalBytes) ? (int) $totalBytes : 0;

        $columns = ['id', 'status', 'started_at', 'finished_at', 'bytes'];
        $last = (clone $query)->latest('started_at')->latest('id')->first($columns);
        $lastOk = $query->where('status', 'success')->latest('started_at')->latest('id')->first($columns);

        $nextRun = null;
        try {
            // Match the scheduler: compute the next run in the app timezone.
            $tz = config('app.timezone');
            $tz = is_string($tz) ? $tz : null;
            $nextRun = Carbon::instance(CronExpression::factory($this->cron)->getNextRunDate(now($tz), 0, false, $tz));
        } catch (\Throwable) {
        }

        return [
            'runs' => $count,
            'ok' => $successes,
            'failed' => $failures,
            'successRate' => $count > 0 ? (int) round($successes / $count * 100) : null,
            'lastStatus' => $this->last_status ?? $last?->status,
            'lastRun' => $last?->started_at,
            'lastDuration' => $lastOk?->durationSeconds(),
            'avgDuration' => $average,
            'lastBytes' => $lastOk?->bytes,
            'totalBytes' => $totalBytes,
            'nextRun' => $nextRun,
        ];
    }
}
