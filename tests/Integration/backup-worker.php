<?php

declare(strict_types=1);

use App\Jobs\RunBackupJob;
use App\Models\BackupDestination;
use App\Models\BackupJob;
use App\Services\Backup\BackupDestinationFactory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

// Driven by test-postgres-restore.sh with isolated local database, cache and storage.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (! app()->environment('testing') || config('queue.default') !== 'redis'
    || config('cache.default') !== 'redis' || config('database.redis.default.host') !== '127.0.0.1'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || ! preg_match('/^ll_restore_[a-f0-9]{16}$/D', DB::scalar('SELECT current_database()'))) {
    throw new RuntimeException('Run only in the isolated PostgreSQL drill.');
}
$role = $argv[1] ?? '';
if ($role === 'enqueue') {
    $target = BackupDestination::create(['name' => 'Queue fixture', 'driver' => 's3', 'config' => []]);
    $job = BackupJob::create([
        'name' => 'Worker test', 'source' => 'database', 'mode' => 'archive',
        'backup_destination_id' => $target->id, 'cron' => '0 3 * * *',
        'retention' => 1, 'encrypt' => true, 'notify_channels' => [],
    ]);
    // Simulate duplicate delivery below the dispatcher's uniqueness check.
    Queue::push(new RunBackupJob($job->id));
    Queue::push(new RunBackupJob($job->id));

    exit(0);
}
if ($role === 'check') {
    $job = BackupJob::where('name', 'Worker test')->sole();
    if ($job->runs()->count() !== 1 || $job->runs()->sole()->status !== 'success'
        || Queue::size() !== 0 || DB::table('failed_jobs')->exists()) {
        throw new RuntimeException('Duplicate or incomplete backup after worker restart.');
    }
    echo "PostgreSQL and Redis: one successful backup after duplicate delivery and worker restart.\n";

    exit(0);
}
$app->instance(BackupDestinationFactory::class, new class extends BackupDestinationFactory
{
    public function make(BackupDestination $destination): Filesystem
    {
        touch(storage_path('running'));
        $deadline = time() + 40;
        while (! file_exists(storage_path('continue'))) {
            if (time() >= $deadline) {
                throw new RuntimeException('Timed out waiting for the competing worker.');
            }
            usleep(100000);
        }

        return new Filesystem(new LocalFilesystemAdapter(storage_path('test-remote')));
    }
});
exit($kernel->call('queue:work', ['--once' => true, '--sleep' => 0, '--tries' => 1]));
