<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\CloudHeartbeat;
use Illuminate\Console\Command;

final class MonitorCloud extends Command
{
    protected $signature = 'cloud:monitor';

    protected $description = 'Check whether the scheduler and each configured queue ran within three minutes';

    public function handle(): int
    {
        $checks = CloudHeartbeat::status();
        foreach ($checks as $role => $ok) {
            $this->line(($ok ? 'OK ' : 'FAIL ').$role);
        }

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }
}
