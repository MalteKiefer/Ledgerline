<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Models\BackupJob;
use App\Models\ErrorEvent;
use App\Providers\AppServiceProvider;
use App\Support\BlobRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Collects operational health signals — queue depth, storage use per module,
 * error counts, last backup, scheduler liveness — from a single place so the
 * System settings card and the Prometheus /metrics endpoint never drift.
 */
class SystemStatus
{
    /**
     * @return array{
     *   version: string,
     *   queue: array{pending: int, failed: int},
     *   storage: array<string, int>,
     *   errors: array{unresolved: int, total: int, lastAt: ?string},
     *   backup: array{lastSuccessAt: ?string, lastVerifyStatus:string,lastVerifyAt:?string,jobs:array<int,array{at:?string,ok:bool,latestOk:bool}>},
     *   scheduler: array{lastRunAt: ?string},
     *   disk: array{free: int, total: int}
     * }
     */
    public function snapshot(): array
    {
        $storage = $this->cachedStorageSizes();

        $lastError = ErrorEvent::whereNull('resolved_at')->max('last_seen_at');
        $jobs = [];
        $lastBackup = $lastVerified = null;
        $missing = $unverified = false;
        foreach (BackupJob::where('enabled', true)->get() as $job) {
            $complete = $job->latestComplete();
            $jobs[$job->id] = [
                'at' => $this->toIso($complete['at']),
                'ok' => $complete['ok'],
                'latestOk' => $complete['at'] !== null && $job->last_status === 'success',
            ];
            $missing = $missing || $complete['at'] === null;
            $unverified = $unverified || ! $complete['ok'] || ! $jobs[$job->id]['latestOk'];
            if ($complete['at'] !== null && ($lastBackup === null || $complete['at']->lt($lastBackup))) {
                $lastBackup = $complete['at'];
            }
            if ($complete['verified'] !== null && ($lastVerified === null || $complete['verified']->lt($lastVerified))) {
                $lastVerified = $complete['verified'];
            }
        }

        $appVersion = config('app.version');

        return [
            'version' => is_scalar($appVersion) ? (string) $appVersion : '',
            'queue' => [
                'pending' => $this->queueSize(),
                'failed' => $this->tableCount('failed_jobs'),
            ],
            'storage' => $storage,
            'errors' => [
                'unresolved' => ErrorEvent::whereNull('resolved_at')->count(),
                'total' => (int) ErrorEvent::sum('count'),
                'lastAt' => $this->toIso($lastError),
            ],
            'backup' => [
                'jobs' => $jobs,
                'lastSuccessAt' => $missing ? null : $this->toIso($lastBackup),
                'lastVerifyStatus' => $jobs !== [] && ! $unverified ? 'ok' : 'failed',
                'lastVerifyAt' => $this->toIso($lastVerified),
            ],
            'scheduler' => [
                'lastRunAt' => $this->schedulerLastRun(),
            ],
            'disk' => [
                'free' => (int) (@disk_free_space(storage_path()) ?: 0),
                'total' => (int) (@disk_total_space(storage_path()) ?: 0),
            ],
        ];
    }

    /** @return array<string, int> */
    private function cachedStorageSizes(): array
    {
        // Only aggregate sizes can tolerate brief staleness. Backup and
        // heartbeat state stay live. The optimization must not gate scraping.
        try {
            return Cache::remember('ops:storage-sizes', 30, $this->storageSizes(...));
        } catch (Throwable) {
            return $this->storageSizes();
        }
    }

    /** @return array<string, int> */
    private function storageSizes(): array
    {
        $sizes = [];
        foreach (BlobRegistry::modules() as $module) {
            $sizes[$module] = (int) BlobRegistry::model($module)::query()->sum('size');
        }
        $database = $this->databaseBytes();

        return $sizes + ['database' => $database, 'total' => array_sum($sizes) + $database];
    }

    private function queueSize(): int
    {
        if (config('queue.default') !== 'redis') {
            return $this->tableCount('jobs');
        }
        $backup = config('queue.backup_queue');
        $separate = is_string($backup) && $backup !== '' && $backup !== config('queue.connections.redis.queue');

        return Queue::size() + ($separate ? Queue::size($backup) : 0);
    }

    private function tableCount(string $table): int
    {
        try {
            return (int) DB::table($table)->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /** On-disk size of the application database (driver-aware, best effort). */
    private function databaseBytes(): int
    {
        try {
            $connection = config('database.default');
            $connection = is_string($connection) ? $connection : '';
            $driver = config("database.connections.{$connection}.driver");

            return match ($driver) {
                'pgsql' => $this->sizeOf(DB::selectOne('select pg_database_size(current_database()) as size')),
                'mysql', 'mariadb' => $this->sizeOf(DB::selectOne(
                    'select sum(data_length + index_length) as size from information_schema.tables where table_schema = database()'
                )),
                'sqlite' => (function () use ($connection): int {
                    $dbPath = config("database.connections.{$connection}.database");

                    return is_string($dbPath) ? (int) (@filesize($dbPath) ?: 0) : 0;
                })(),
                default => 0,
            };
        } catch (Throwable) {
            return 0;
        }
    }

    /** Read the numeric `size` column from a selectOne() row, defaulting to 0. */
    private function sizeOf(mixed $row): int
    {
        $size = is_object($row) ? ($row->size ?? null) : null;

        return is_numeric($size) ? (int) $size : 0;
    }

    /** Parse a mixed DB timestamp value to an ISO-8601 string, or null. */
    private function toIso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) && ! is_int($value) && ! $value instanceof \DateTimeInterface) {
            return null;
        }

        return CarbonImmutable::parse($value)->toIso8601String();
    }

    /** Latest recorded run across all scheduled maintenance tasks. */
    private function schedulerLastRun(): ?string
    {
        try {
            $latest = null;
            foreach (app(Schedule::class)->events() as $event) {
                $name = AppServiceProvider::cronName($event);
                $run = Cache::get(AppServiceProvider::cronRunKey($name));
                $at = is_array($run) ? ($run['at'] ?? null) : null;
                if (is_string($at) && ($latest === null || $at > $latest)) {
                    $latest = $at;
                }
            }

            return $latest !== null ? CarbonImmutable::parse($latest)->toIso8601String() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
