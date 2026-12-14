<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Models\BackupDestination;
use App\Models\BackupJob;
use App\Models\SharedVault;
use App\Models\User;
use App\Services\Backup\BackupDestinationFactory;
use App\Services\Backup\BackupManager;
use App\Support\BlobRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use PharData;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FullBackupRestoreTest extends TestCase
{
    public static function modes(): array
    {
        return [['mirror'], ['archive']];
    }

    #[DataProvider('modes')]
    public function test_all_sources_restore_from_two_successive_backups(string $mode): void
    {
        // DatabaseSource needs a committed SQLite file, not the suite's in-memory transaction.
        $database = Storage::fake('backup-database')->path('source.sqlite');
        touch($database);
        config([
            'database.default' => 'backup_fixture',
            'database.connections.backup_fixture' => ['driver' => 'sqlite', 'database' => $database],
            'files.disk' => 'files',
            'backup.reconcile_hours' => 24,
        ]);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $files = Storage::fake('files');
        $remote = Storage::fake('backup-remote');
        $this->partialMock(BackupDestinationFactory::class)
            ->shouldReceive('make')->andReturn($remote->getDriver());

        $user = User::factory()->create();
        $vault = SharedVault::forceCreate(['owner_id' => $user->id, 'kind' => 'folder']);
        $destination = BackupDestination::create(['name' => 'Local', 'driver' => 's3', 'config' => []]);
        $job = BackupJob::create([
            'name' => 'Complete', 'source' => 'all', 'mode' => $mode,
            'backup_destination_id' => $destination->id, 'cron' => '0 3 * * *',
            'retention' => 2, 'encrypt' => false, 'notify_channels' => [],
        ]);

        $this->travelTo(now()->startOfHour());
        $expected = [];
        foreach ([1, 2] as $generation) {
            $this->travel(1)->minute();
            foreach (BlobRegistry::modules() as $index => $module) {
                $blob = (string) Str::uuid();
                $key = BlobRegistry::prefix($module).'/'.$blob;
                $expected[$key] = random_bytes(128);
                $files->put($key, $expected[$key]);
                $owner = $module === 'shared-folders'
                    ? ['owner_id' => $user->id, 'vault_id' => $vault->id]
                    : ['user_id' => $user->id];
                BlobRegistry::model($module)::create($owner + [
                    'blob' => $blob, 'size' => strlen($expected[$key]),
                    // Separate high water marks, with the second write in the same hour.
                    'created_at' => now()->subHours($index)->startOfHour(),
                ]);
            }

            app(BackupManager::class)->run($job->refresh());
            $runs = $job->runs()->orderByDesc('id')->limit(count(BackupJob::SOURCES))->get();
            $this->assertSame(count(BackupJob::SOURCES) * $generation, $job->runs()->count());
            foreach ($runs as $run) {
                $this->assertSame('success', $run->status, (string) $run->log);
            }

            $restored = Storage::fake('backup-restored');
            $prefix = 'complete-'.$job->id.'/sources/';
            $dumps = $remote->files($prefix.'database');
            $this->assertCount($generation, $dumps);
            $restored->put('restored.sqlite', gzdecode($remote->get(end($dumps))));
            $db = new PDO('sqlite:'.$restored->path('restored.sqlite'));
            foreach (BlobRegistry::modules() as $module) {
                $directory = $prefix.$module.'/';
                if ($mode === 'archive') {
                    $archives = $remote->files($directory);
                    $this->assertCount($generation, $archives, $module);
                    (new PharData($remote->path(end($archives))))->extractTo($restored->path(''));
                } else {
                    foreach ($remote->allFiles($directory) as $path) {
                        $restored->put(Str::after($path, $directory), $remote->get($path));
                    }
                }

                $model = BlobRegistry::model($module);
                $table = (new $model)->getTable();
                $blobs = $db->query("SELECT blob FROM $table")->fetchAll(PDO::FETCH_COLUMN);
                $this->assertCount($generation, $blobs, $module);
                foreach ($blobs as $blob) {
                    $key = BlobRegistry::prefix($module).'/'.$blob;
                    $this->assertSame($expected[$key], $restored->get($key), $key);
                }
            }
            unset($db);
        }
        $this->artisan('backups:verify')->assertSuccessful();
        $this->artisan('backups:verify', ['--require-full' => true])->assertFailed();
        // Another job's current success must not hide an overdue database backup.
        $overdue = $job->replicate();
        $overdue->source = 'database';
        $overdue->save();
        $this->artisan('backups:verify')->assertFailed();
        $old = $job->runs()->where('source', 'database')->latest('id')->firstOrFail()->replicate();
        $old->finished_at = now()->subDays(5);
        $overdue->runs()->save($old);
        $this->artisan('backups:verify')->assertFailed();
        $overdue->delete();
        $this->assertSame(10, $job->runs()->where('verify_status', 'ok')->count());

        if ($mode === 'archive') {
            $archive = $remote->files($prefix.'gallery/')[1];
            $remote->put($archive, $remote->get($archive).'corrupt');
            $this->artisan('backups:verify')->assertFailed();
            $this->assertSame('failed', $job->runs()->where('source', 'gallery')->latest('id')->first()->verify_status);
        }

        // Losing the database must fail verification even if the last blob source is intact.
        $remote->delete(end($dumps));
        $this->artisan('backups:verify')->assertFailed();
        $this->assertSame('failed', $job->runs()->where('source', 'database')->latest('id')->first()->verify_status);
        // A same-size unrelated object must never stand in for a registered blob.
        $missing = $files->files('files')[0];
        $files->delete($missing);
        $files->put('files/'.Str::uuid(), $expected[$missing]);
        config(['backup.reconcile_hours' => 0]);
        $failed = app(BackupManager::class)->run($job->refresh());
        $this->assertSame('files', $failed->source);
        $this->assertSame('failed', $failed->status);
        $this->assertSame('failed', $job->refresh()->last_status);
        $this->assertStringContainsString('registered blob is missing', $failed->message);
        if ($mode === 'mirror') {
            $this->assertSame($expected[$missing], $remote->get($prefix.'files/'.$missing));
        } else {
            $this->assertCount(2, $remote->files($prefix.'files'));
        }
        $files->put($missing, 'short');
        $truncated = app(BackupManager::class)->run($job->refresh());
        $this->assertSame('failed', $truncated->status);
        $this->assertStringContainsString('wrong size', $truncated->message);
        DB::disconnect('backup_fixture');
    }
}
