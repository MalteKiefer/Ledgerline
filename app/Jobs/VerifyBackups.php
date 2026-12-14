<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Symfony\Component\Console\Output\NullOutput;

/** Keep potentially long archive reads off the scheduler's minute loop. */
final class VerifyBackups implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;

    public int $uniqueFor = 3900;

    public int $tries = 1;

    public function __construct()
    {
        $queue = config('queue.backup_queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(): void
    {
        if (Artisan::call('backups:verify', [], new NullOutput) !== 0) {
            throw new RuntimeException('Backup verification failed. Check the backup run status.');
        }
    }
}
