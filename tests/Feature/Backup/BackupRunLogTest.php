<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Models\BackupDestination;
use App\Models\BackupJob;
use App\Services\Backup\BackupDestinationFactory;
use App\Services\Backup\BackupManager;
use App\Services\Backup\BackupVerifier;
use App\Services\Notifications\ChannelNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class BackupRunLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_backup_errors_and_notifications_never_expose_driver_text_or_labels(): void
    {
        $canary = 'PrivateBackupCanary123';
        $destination = BackupDestination::create(['name' => $canary, 'driver' => 's3', 'config' => ['secret' => $canary]]);
        $job = BackupJob::create([
            'name' => $canary, 'source' => 'files', 'backup_destination_id' => $destination->id,
            'cron' => '0 3 * * *', 'retention' => 3, 'notify_channels' => ['webhook'], 'enabled' => true,
        ]);
        $this->mock(BackupDestinationFactory::class)->shouldReceive('make')->twice()
            ->andThrow(new RuntimeException($canary, previous: new RuntimeException($canary)));
        $payload = [];
        $this->mock(ChannelNotifier::class)->shouldReceive('webhook')->once()
            ->andReturnUsing(static function ($settings, $message) use (&$payload): void {
                $payload = $message;
            });

        $run = app(BackupManager::class)->run($job);
        $this->assertSame('failed', $run->status);
        $this->assertSame('failed', $payload['status']);
        $this->assertStringNotContainsString($canary, serialize([$run->log, $run->message, $payload]));

        $run->update(['status' => 'success', 'filename' => 'archive.enc']);
        $result = app(BackupVerifier::class)->verify($run, $canary);
        $this->assertFalse($result['ok']);
        $this->assertSame('failed', $run->refresh()->verify_status);
        $this->assertStringNotContainsString($canary, serialize([$run->verify_message, $result]));
    }

    public function test_a_failed_run_records_a_step_log_with_the_cause(): void
    {
        // A job with no destination fails early; the run log should capture it.
        // Use a file source: a database source is rejected even earlier (it must
        // be encrypted), which would mask the missing-destination path this covers.
        $job = BackupJob::create([
            'name' => 'No dest', 'source' => 'files', 'backup_destination_id' => null,
            'cron' => '0 3 * * *', 'retention' => 3, 'notify_channels' => [], 'enabled' => true,
        ]);

        $run = app(BackupManager::class)->run($job);

        $this->assertSame('failed', $run->status);
        $this->assertNotNull($run->log);
        $this->assertStringContainsString('started', $run->log);
        $this->assertStringContainsString('FAILED', $run->log);
        $this->assertStringContainsString('No destination', $run->log);
    }
}
