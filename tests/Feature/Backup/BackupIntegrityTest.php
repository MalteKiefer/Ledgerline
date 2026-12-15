<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Models\BackupDestination;
use App\Models\BackupJob;
use App\Models\GalleryBlob;
use App\Models\User;
use App\Services\Backup\BackupDestinationFactory;
use App\Services\Backup\BackupManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use ReflectionMethod;
use Tests\TestCase;

final class BackupIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_retention_compares_missing_and_real_modification_times_in_seconds(): void
    {
        $fs = $this->mock(Filesystem::class);
        $fs->shouldReceive('listContents')->andReturn(new DirectoryListing([
            new FileAttributes('job/2026-01-03_090000.sql.gz', lastModified: strtotime('2026-01-03 09:00:00')),
            new FileAttributes('job/2026-01-02_090000.sql.gz'),
        ]));
        $fs->shouldReceive('delete')->once()->with('job/2026-01-02_090000.sql.gz');
        $this->assertSame(1, (new ReflectionMethod(BackupManager::class, 'prune'))
            ->invoke(app(BackupManager::class), $fs, 'job', 2, 'job/2026-01-04_090000.sql.gz'));
    }

    private function job(string $source): BackupJob
    {
        $dest = BackupDestination::create(['name' => 'D', 'driver' => 's3', 'config' => []]);

        return BackupJob::create([
            'name' => 'Job', 'source' => $source, 'mode' => 'mirror', 'backup_destination_id' => $dest->id,
            'cron' => '0 3 * * *', 'retention' => 1, 'notify_channels' => [], 'enabled' => true, 'encrypt' => false,
        ]);
    }

    public function test_single_archive_retains_verified_generation_if_replacement_has_same_size_but_is_corrupt(): void
    {
        $job = $this->job('gallery');
        $job->update(['mode' => 'archive']);
        config(['files.disk' => 'files']);
        Storage::fake('files');
        $remote = Storage::fake('verified-archive');
        $fs = new class(new LocalFilesystemAdapter($remote->path(''))) extends Filesystem
        {
            public bool $corruptNext = false;

            public function writeStream(string $location, $contents, array $config = []): void
            {
                parent::writeStream($location, $contents, $config);
                if ($this->corruptNext) {
                    $this->corruptNext = false;
                    $original = $this->read($location);
                    $this->write($location, chr(ord($original[0]) ^ 1).substr($original, 1));
                }
            }
        };
        $this->partialMock(BackupDestinationFactory::class)->shouldReceive('make')->andReturn($fs);

        $manager = app(BackupManager::class);
        $first = $manager->run($job->refresh());
        $this->assertSame('success', $first->status);
        $this->assertSame('ok', $first->verify_status);

        $fs->corruptNext = true;
        $second = $manager->run($job->refresh());
        $this->assertSame('failed', $second->status);
        $this->assertSame('failed', $second->verify_status);
        $this->assertSame([$first->filename], $remote->allFiles());
        $this->assertSame($first->archive_sha256, hash('sha256', $remote->get($first->filename)));
    }

    public function test_incomplete_batch_does_not_refresh_other_job_or_global_age(): void
    {
        config(['ops.metrics_token' => 'test']);
        $this->freezeTime();
        $job = $this->job('all');
        $other = $this->job('database');
        $other->runs()->create(['source' => 'database', 'status' => 'success', 'filename' => 'test.sql.gz',
            'finished_at' => now()->subMinutes(30), 'started_at' => now()->subHour()]);
        $batch = (string) Str::uuid();
        foreach (BackupJob::SOURCES as $name) {
            $job->runs()->create(['source' => $name, 'batch_id' => $batch,
                'status' => $name === 'files' ? 'failed' : 'success',
                'filename' => $name, 'finished_at' => now(), 'started_at' => now()->subMinute()]);
        }
        $this->withToken('test')->get('/metrics')->assertOk()
            ->assertSee('ledgerline_backup_age_seconds -1', false)
            ->assertSee('ledgerline_backup_job_last_success_timestamp_seconds{backup_id="'.$job->id.'"} 0', false)
            ->assertSee('ledgerline_backup_job_last_success_timestamp_seconds{backup_id="'.$other->id.'"} '.now()->subMinutes(30)->timestamp, false);
        $job->runs()->where('source', 'files')->update(['status' => 'success']);
        $this->withToken('test')->get('/metrics')->assertOk()->assertSee('ledgerline_backup_age_seconds 1800', false);
    }

    public function test_unchanged_boundary_avoids_remote_heads_without_missing_late_hour_writes(): void
    {
        $job = $this->job('gallery');
        $user = User::factory()->create();
        config(['files.disk' => 'files', 'backup.reconcile_hours' => 24]);
        $files = Storage::fake('files');
        $remote = Storage::fake('indexed-mirror');
        $fs = new class(new LocalFilesystemAdapter($remote->path(''))) extends Filesystem
        {
            public int $calls = 0;

            public function fileExists(string $location): bool
            {
                $this->calls++;

                return parent::fileExists($location);
            }
        };
        $this->partialMock(BackupDestinationFactory::class)->shouldReceive('make')->andReturn($fs);
        $this->freezeTime();
        foreach ([1, 2] as $round) {
            $id = (string) Str::uuid();
            $files->put('gallery/'.$id, 'abc');
            GalleryBlob::create(['blob' => $id, 'user_id' => $user->id, 'size' => 3, 'created_at' => now()->startOfHour()]);
            $this->assertSame('success', app(BackupManager::class)->run($job->refresh())->status);
            $this->assertTrue($remote->exists('job-'.$job->id.'/gallery/'.$id));
            $fs->calls = 0;
            $this->assertSame('success', app(BackupManager::class)->run($job->refresh())->status);
            $this->assertSame(0, $fs->calls);
        }
    }
}
