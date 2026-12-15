<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\CloudHeartbeat;
use App\Jobs\RunBackupJob;
use App\Jobs\VerifyBackups;
use App\Providers\AppServiceProvider;
use App\Support\BlobStore;
use Illuminate\Support\Facades\Cache;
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
            $app->bound(Illuminate\Foundation\Cloud\ExceptionReporter::class),config('security.block_private_hosts')]);
        CODE;
        $environment = ['FILES_DISK' => 'private-test', 'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => sys_get_temp_dir().'/'.bin2hex(random_bytes(12))];
        $default = new Process([PHP_BINARY, '-r', $script], base_path(), $environment + ['SECURITY_BLOCK_PRIVATE_HOSTS' => false]);
        $this->assertSame('["private",true,true,"when_required",false,true]', $default->mustRun()->getOutput());

        $empty = new Process([PHP_BINARY, '-r', $script], base_path(), $environment + ['SECURITY_BLOCK_PRIVATE_HOSTS' => '']);
        $this->assertSame('["private",true,true,"when_required",false,true]', $empty->mustRun()->getOutput());

        $override = new Process([PHP_BINARY, '-r', $script], base_path(), $environment + ['SECURITY_BLOCK_PRIVATE_HOSTS' => 'false']);
        $this->assertSame('["private",true,true,"when_required",false,false]', $override->mustRun()->getOutput());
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

    public function test_monitor_requires_recent_scheduler_and_worker_signals_without_printing_queue_names(): void
    {
        config(['queue.default' => 'database', 'queue.backup_queue' => 'private-lane']);
        Queue::fake();
        $this->freezeTime();
        $this->artisan('cloud:monitor')->expectsOutput('FAIL scheduler')->assertFailed();
        Cache::put(AppServiceProvider::cronRunKey('cloud:heartbeat'), ['at' => now()->toIso8601String(), 'ok' => true]);
        CloudHeartbeat::dispatchChecks();
        CloudHeartbeat::dispatchChecks();
        Queue::assertPushed(CloudHeartbeat::class, 2);
        Queue::assertPushedOn('private-lane', CloudHeartbeat::class);
        $this->artisan('cloud:monitor')->expectsOutput('OK scheduler')->expectsOutput('FAIL backup_worker')->assertFailed();
        foreach (Queue::pushed(CloudHeartbeat::class) as $job) {
            $job->handle();
        }
        $this->artisan('cloud:monitor')->expectsOutput('OK worker')->expectsOutput('OK backup_worker')
            ->doesntExpectOutputToContain('private-lane')->assertSuccessful();
        $this->travel(4)->minutes();
        foreach (Queue::pushed(CloudHeartbeat::class) as $job) {
            $job->handle();
        }
        $this->artisan('cloud:monitor')->expectsOutput('FAIL worker')->expectsOutput('FAIL backup_worker')->assertFailed();
    }

    public function test_lost_probe_is_replaced_before_the_heartbeat_expires(): void
    {
        config(['queue.default' => 'database', 'queue.backup_queue' => 'private-lane']);
        Queue::fake();
        $this->freezeTime();
        CloudHeartbeat::dispatchChecks();
        $this->travel(1)->minute();
        CloudHeartbeat::dispatchChecks();
        Queue::assertPushed(CloudHeartbeat::class, 2);
        $this->travel(1)->minute();
        CloudHeartbeat::dispatchChecks();
        Queue::assertPushed(CloudHeartbeat::class, 4);
    }

    public function test_monitor_does_not_count_synchronous_execution_as_worker_liveness(): void
    {
        config(['queue.default' => 'sync']);
        $this->artisan('cloud:monitor')->expectsOutput('FAIL queue_config')->assertFailed();
    }

    public function test_cloud_check_rejects_reused_keys_insecure_endpoints_and_cross_site_sessions(): void
    {
        config([
            'session.secure' => true, 'session.encrypt' => true, 'session.http_only' => true,
            'session.driver' => 'database', 'session.same_site' => 'none',
            'files.disk' => 'files', 'filesystems.disks.files.bucket' => 'private',
            'filesystems.disks.files.url' => null, 'filesystems.disks.files.endpoint' => 'http://example.test',
            'app.previous_keys' => ['private-marker'], 'backup.passphrase' => 'private-marker',
        ]);
        $this->artisan('cloud:check')
            ->expectsOutput('FAIL Secure shared sessions')
            ->expectsOutput('FAIL Private S3 configuration')
            ->expectsOutput('FAIL External archive passphrase')
            ->doesntExpectOutputToContain('private-marker')->assertFailed();
    }
}
