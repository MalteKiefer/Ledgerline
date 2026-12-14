<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunBackupJob;
use App\Jobs\VerifyBackups;
use App\Support\BlobStore;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class CloudRuntimeTest extends TestCase
{
    public function test_cloud_bootstrap_retains_private_streams_and_suppresses_duplicate_reporting(): void
    {
        $script = <<<'CODE'
        require 'vendor/autoload.php';
        $_SERVER['LARAVEL_CLOUD']='1';
        $_SERVER['LARAVEL_CLOUD_DISK_CONFIG']=json_encode([[
            'disk'=>'private-test','access_key_id'=>'test','access_key_secret'=>'test','bucket'=>'private',
            'url'=>null,'endpoint'=>'https://storage.example.test',
        ]]);
        $_SERVER['LARAVEL_CLOUD_EXCEPTIONS']='{"capture_request_payload":true}';
        $app=require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $disk=config('filesystems.disks.private-test');
        echo json_encode([$disk['bucket'],$disk['stream_reads'],$disk['throw'],$disk['request_checksum_calculation'],
            $app->bound(Illuminate\Foundation\Cloud\ExceptionReporter::class)]);
        CODE;
        $process = new Process([PHP_BINARY, '-r', $script], base_path(), ['FILES_DISK' => 'private-test', 'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => sys_get_temp_dir().'/'.bin2hex(random_bytes(12))]);
        $this->assertSame('["private",true,true,"when_required",false]', $process->mustRun()->getOutput());
    }

    public function test_queue_is_deduplicated_per_job_and_scheduler_uses_shared_mutexes(): void
    {
        config(['queue.backup_queue' => 'backups']);
        Queue::fake();
        foreach ([1, 1, 2] as $id) {
            RunBackupJob::dispatch($id);
        }
        VerifyBackups::dispatch();
        VerifyBackups::dispatch();
        Queue::assertPushed(RunBackupJob::class, 2);
        Queue::assertPushed(VerifyBackups::class, 1);
        Queue::assertPushedOn('backups', RunBackupJob::class);
        Queue::assertPushedOn('backups', VerifyBackups::class);
        foreach (Schedule::events() as $event) {
            $this->assertTrue($event->onOneServer);
        }
    }

    public function test_cloud_rejects_local_or_public_blob_storage(): void
    {
        $previous = $_SERVER['LARAVEL_CLOUD'] ?? null;
        $_SERVER['LARAVEL_CLOUD'] = '1';
        try {
            config(['files.disk' => 'files', 'filesystems.disks.files.bucket' => 'test', 'filesystems.disks.files.url' => 'https://public.example.test']);
            $this->assertFalse(BlobStore::hasPrivateBucket());
            config(['files.disk' => 'local']);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('dedicated private S3 disk');
            BlobStore::disk();
        } finally {
            unset($_SERVER['LARAVEL_CLOUD']);
            if ($previous !== null) {
                $_SERVER['LARAVEL_CLOUD'] = $previous;
            }
        }
    }

    public function test_cloud_check_warns_about_idle_connections_during_long_backups(): void
    {
        config(['database.redis.client' => 'predis', 'cache.default' => 'redis', 'queue.default' => 'redis']);
        $this->artisan('cloud:check')->expectsOutputToContain('Long backups may outlive idle Valkey connections')->assertFailed();
    }

    public function test_local_settings_fail_cloud_check_without_exposing_credentials(): void
    {
        config(['backup.passphrase' => 'private-marker', 'files.disk' => 'local']);
        $this->artisan('cloud:check --probe')->expectsOutput('FAIL Private S3 configuration')->doesntExpectOutputToContain('private-marker')->assertFailed();
    }
}
