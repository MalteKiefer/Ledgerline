<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Providers\AppServiceProvider;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Timestamp only, no request, account, job payload or storage identifiers. */
final class CloudHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // A worker from the previous release can fail before deserializing this
    // job and releasing the lock. Retry within the three minute health window.
    public int $uniqueFor = 90;

    public int $tries = 1;

    public function __construct(private string $role, private int $sent)
    {
        $this->onQueue(self::queues()[$role]);
    }

    /** @return array<string, string> */
    private static function queues(): array
    {
        $default = config()->string('queue.connections.'.config()->string('queue.default').'.queue');
        $backup = config('queue.backup_queue');
        $queues = ['worker' => $default];
        if (is_string($backup) && $backup !== '' && $backup !== $default) {
            $queues['backup_worker'] = $backup;
        }

        return $queues;
    }

    public static function dispatchChecks(): void
    {
        foreach (array_keys(self::queues()) as $role) {
            self::dispatch($role, now()->getTimestamp());
        }
    }

    public function uniqueId(): string
    {
        return $this->role;
    }

    public function handle(): void
    {
        // Never turn a delayed job into a fresh signal.
        if ($this->sent >= now()->subMinutes(3)->getTimestamp()) {
            Cache::put('cloud:heartbeat:'.$this->role, $this->sent, 180);
        }
    }

    /** @return array<string, bool> */
    public static function status(): array
    {
        try {
            if (! in_array(config('queue.default'), ['database', 'redis'], true)) {
                return ['queue_config' => false];
            }
            $now = now()->getTimestamp();
            $run = Cache::get(AppServiceProvider::cronRunKey('cloud:heartbeat'));
            $at = is_array($run) && ($run['ok'] ?? false) === true && is_string($run['at'] ?? null) ? strtotime($run['at']) : false;
            $checks = ['scheduler' => $at !== false && $at <= $now && $at >= $now - 180];
            foreach (array_keys(self::queues()) as $role) {
                $sent = Cache::get('cloud:heartbeat:'.$role);
                $checks[$role] = is_int($sent) && $sent <= $now && $sent >= $now - 180;
            }

            return $checks;
        } catch (Throwable) {
            return ['heartbeat_access' => false];
        }
    }
}
