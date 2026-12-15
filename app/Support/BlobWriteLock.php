<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class BlobWriteLock
{
    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function run(string $scope, int $userId, Closure $write)
    {
        $key = $scope.'-write:'.$userId;
        try {
            return Cache::lock($key, 120)->block(20, static function () use ($key, $write) {
                if (DB::getDriverName() !== 'pgsql') {
                    return $write();
                }

                // A slow object store can outlive the cache lease. This second
                // lock is transaction scoped, including behind a connection pool.
                return DB::transaction(static function () use ($key, $write) {
                    $lock = DB::scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
                    abort_unless(in_array($lock, [true, 1, '1', 't'], true), 429, __('files.busy'));

                    return $write();
                });
            });
        } catch (LockTimeoutException) {
            abort(429, __('files.busy'));
        }
    }
}
