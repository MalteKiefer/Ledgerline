<?php

declare(strict_types=1);

use App\Models\BackupDestination;
use App\Models\BackupJob;
use App\Models\BackupRun;
use App\Models\SharedVault;
use App\Models\User;
use App\Models\Vault;
use App\Services\Backup\ArchiveCipher;
use App\Services\Backup\BackupDestinationFactory;
use App\Support\BlobRegistry;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\Filesystem;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process;

// This offline entry point is not exposed as an application route or Artisan command.
$options = getopt('', ['confirm:', 'objects:', 'mib:', 'archive-disk:', 'run-id:', 'cleanup', 'rto-seconds:', 'rpo-seconds:']);
if (($options['confirm'] ?? null) !== 'isolated-synthetic' || getenv('LEDGERLINE_RESTORE_DRILL_ENABLED') !== '1') {
    fwrite(STDERR, "Refusing to run without explicit synthetic drill authorization.\n");
    exit(2);
}
umask(0077);
$project = is_file(__DIR__.'/../artisan') ? dirname(__DIR__) : getcwd();
require $project.'/vendor/autoload.php';
$app = require $project.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

final class CloudRestoreDrill
{
    /** @var array<string, mixed> */
    private array $databaseConfig;

    private Connection $admin;

    private AwsS3V3Adapter $originals;

    private AwsS3V3Adapter $recovered;

    private AwsS3V3Adapter $archiveDisk;

    private Filesystem $archives;

    private string $activeDatabase;

    private string $restoredDatabase;

    private string $temporary;

    private string $prefix;

    private string $phase = 'preflight';

    /** @var array<string, array{size: int, sha256: string}> */
    private array $inventory = [];

    /** @param array<string, string|false|array<int, string|false>> $options */
    public function __construct(private Kernel $kernel, private array $options) {}

    public function run(): int
    {
        try {
            $id = $this->options['run-id'] ?? bin2hex(random_bytes(8));
            $this->require(is_string($id) && preg_match('/^[a-f0-9]{16}$/D', $id) === 1);
            $this->require(! array_key_exists('cleanup', $this->options) || isset($this->options['run-id']));
            $objects = $this->number('objects', 1000, 9, 10000);
            $bytes = 1048576 * $this->number('mib', 1024, 1, 2048);
            $this->require(intdiv($bytes + $objects - 1, $objects) <= 8 * 1048576);
            $rtoLimit = $this->number('rto-seconds', 1800, 1, 86400);
            $rpoLimit = $this->number('rpo-seconds', 86400, 1, 604800);
            $this->preflight($id);
            if (array_key_exists('cleanup', $this->options)) {
                return $this->cleanup(true) ? 0 : 1;
            }
        } catch (Throwable $e) {
            fwrite(STDERR, json_encode(['status' => 'refused', 'phase' => 'preflight', 'error' => class_basename($e)])."\n");

            return 2;
        }

        $success = false;
        $owned = false;
        $writer = null;
        try {
            $this->phase = 'claim';
            // Neither the normal run nor its cleanup may reuse a previous namespace.
            foreach ([$this->originals, $this->archiveDisk, $this->recovered] as $disk) {
                $this->require(! $disk->getDriver()->listContents('', true)->toArray());
            }
            $this->require($this->admin->selectOne('SELECT 1 FROM pg_database WHERE datname IN (?, ?)', [$this->activeDatabase, $this->restoredDatabase]) === null);
            $this->require((float) disk_free_space(sys_get_temp_dir()) > 4 * $bytes + 256 * 1048576);
            $this->temporary = sys_get_temp_dir().'/ledgerline-cloud-restore-'.$id;
            $this->require(@mkdir($this->temporary, 0700));
            $owned = true;
            $this->emit(['status' => 'started', 'run_id' => $id, 'objects' => $objects, 'plaintext_bytes' => $bytes,
                'started_at_utc' => gmdate(DATE_ATOM)]);
            $this->admin->statement('CREATE DATABASE "'.$this->activeDatabase.'"');
            $this->admin->statement('CREATE DATABASE "'.$this->restoredDatabase.'"');
            $this->useSource();
            $this->require($this->kernel->call('migrate', ['--force' => true]) === 0);
            $this->phase = 'seed';
            $password = bin2hex(random_bytes(24));
            $recovery = bin2hex(random_bytes(24));
            $archivePassphrase = bin2hex(random_bytes(32));
            config(['backup.passphrase' => $archivePassphrase, 'backup.part_mib' => 16]);
            $seedStart = hrtime(true);
            $this->seed($objects, $bytes, $password, $recovery);
            $seedDuration = (hrtime(true) - $seedStart) / 1e9;

            $this->phase = 'scheduled-backup';
            $job = $this->backupJob();
            DB::statement("INSERT INTO drill_writes(stage) VALUES ('before-oldest')");
            $writer = $this->startBackgroundWrites();
            $firstStart = hrtime(true);
            $first = $this->runBackup($job);
            $firstDuration = (hrtime(true) - $firstStart) / 1e9;
            $this->require($writer->wait() === 0 && DB::table('drill_background_writes')->count() === 120, 'all source background writes committed');

            // Distinguish the two retained generations using committed writes.
            DB::statement("INSERT INTO drill_writes(stage) VALUES ('between-generations')");
            $secondStart = hrtime(true);
            $second = $this->runBackup($job);
            $secondDuration = (hrtime(true) - $secondStart) / 1e9;
            $this->require($job->completeBatchIds(2) === [$second[0]->batch_id, $first[0]->batch_id]);
            $incident = $this->commitIncident();

            $restoreStart = hrtime(true);
            $this->phase = 'restore';
            $seen = [];
            foreach ($first as $run) {
                $this->restoreArchive($run, $archivePassphrase, $seen);
            }
            $this->require(count($seen) === $objects && array_diff_key($this->inventory, $seen) === []);

            $this->phase = 'validate-restored-state';
            $this->useRestored();
            $this->checkLedger();
            $this->checkVault($password, false);
            $this->checkVault($recovery, true);
            $stages = DB::table('drill_writes')->pluck('stage')->all();
            $this->require($stages === ['before-oldest']);
            $recoveredWrites = DB::table('drill_background_writes')->count();
            $this->require($recoveredWrites >= 1 && $recoveredWrites < 120, 'snapshot captures a committed prefix of concurrent writes');
            $last = DB::scalar('SELECT extract(epoch FROM GREATEST(
                (SELECT max(committed_at) FROM drill_writes),
                (SELECT max(committed_at) FROM drill_background_writes)
            ))');
            $this->require(is_numeric($last) && $incident >= (float) $last);
            DB::statement("INSERT INTO drill_writes(stage) VALUES ('ready-for-writes')");
            $this->require(DB::table('drill_writes')->where('stage', 'ready-for-writes')->exists());
            $rto = (hrtime(true) - $restoreStart) / 1e9;
            $rpo = $incident - (float) $last;
            $success = $rto <= $rtoLimit && $rpo <= $rpoLimit && max($firstDuration, $secondDuration) <= 3600;
            $this->emit([
                'status' => $success ? 'verified' : 'target-missed',
                'sources' => count($first),
                'worker_queue' => 'database',
                'worker_path' => 'backups:run-due, queue:work --once',
                'generations_verified' => 2,
                'seed_seconds' => round($seedDuration, 3),
                'backup_seconds' => [round($firstDuration, 3), round($secondDuration, 3)],
                'concurrent_source_commits' => 120, 'concurrent_commits_in_oldest_snapshot' => $recoveredWrites,
                'objects_verified' => count($seen),
                'ciphertext_bytes_verified' => array_sum(array_column($this->inventory, 'size')),
                'native_sodium_unlocks' => ['passphrase', 'recovery-code'],
                'recovery_point_utc' => gmdate(DATE_ATOM, (int) $last),
                'incident_utc' => gmdate(DATE_ATOM, (int) $incident),
                'rto_seconds' => round($rto, 3), 'rto_limit_seconds' => $rtoLimit,
                'rpo_seconds' => round($rpo, 3), 'rpo_limit_seconds' => $rpoLimit,
                'ready_at_utc' => gmdate(DATE_ATOM),
                'linux_peak_rss_bytes' => $this->peakRss(),
            ]);
        } catch (Throwable $e) {
            // Provider and subprocess diagnostics can contain credentials. Emit only phase and exception type.
            $this->emit(['status' => 'failed', 'phase' => $this->phase, 'error' => class_basename($e),
                'check' => $e instanceof RestoreDrillInvariant ? $e->getMessage() : null]);
        } finally {
            if ($writer?->isRunning()) {
                $writer->stop(1);
            }
            if ($owned && ! $this->cleanup()) {
                $success = false;
            }
        }

        return $success ? 0 : 1;
    }

    private function preflight(string $id): void
    {
        $this->require(config('database.default') === 'pgsql' && extension_loaded('sodium') && extension_loaded('pdo_sqlite'));
        $adminName = config('database.connections.pgsql-unpooled') !== null ? 'pgsql-unpooled' : 'pgsql';
        $this->admin = DB::connection($adminName);
        $this->require(intdiv((int) $this->admin->scalar('SHOW server_version_num'), 10000) >= 18);
        $this->require($this->admin->scalar('SELECT rolcreatedb OR rolsuper FROM pg_roles WHERE rolname = current_user') === true);
        $this->databaseConfig = array_diff_key($this->admin->getConfig(), array_flip(['url', 'read', 'write', 'name']));
        $this->activeDatabase = 'll_restore_drill_'.$id.'_source';
        $this->restoredDatabase = 'll_restore_drill_'.$id.'_target';
        $this->prefix = 'ledgerline-restore-drills/'.$id;
        $this->require($this->admin->scalar('SELECT pg_try_advisory_lock(hashtextextended(?, 0))', [$this->prefix]) === true,
            'exclusive drill namespace');
        $this->require(! in_array($this->admin->scalar('SELECT current_database()'), [$this->activeDatabase, $this->restoredDatabase], true));

        $filesName = config('files.disk');
        $archiveName = $this->options['archive-disk'] ?? 'archives';
        $this->require(is_string($filesName) && is_string($archiveName) && preg_match('/^[a-z][a-z0-9_-]*$/D', $archiveName) === 1);
        $file = $this->diskConfig($filesName);
        $archive = $this->diskConfig($archiveName);
        $this->require($file['bucket'] !== $archive['bucket']);
        $this->originals = $this->scoped($file, 'source');
        $this->recovered = $this->scoped($file, 'recovered');
        $this->archiveDisk = $this->scoped($archive, 'archives');
        // Keep real bucket credentials in process memory, even within synthetic DB snapshots.
        $this->archives = app(BackupDestinationFactory::class)->makeFromParts('s3', [
            'bucket' => $archive['bucket'], 'endpoint' => $archive['endpoint'] ?? null,
            'key' => $archive['key'], 'secret' => $archive['secret'],
            'region' => $archive['region'], 'use_path_style' => $archive['use_path_style_endpoint'] ?? true,
            'path' => $this->prefix.'/archives',
        ]);
        app()->instance(BackupDestinationFactory::class, new class($this->archives) extends BackupDestinationFactory
        {
            public function __construct(private Filesystem $files) {}

            public function make(BackupDestination $destination): Filesystem
            {
                return $this->files;
            }
        });
        // The archive runner ordinarily requires a private named Cloud disk.
        // Set an alias for this process only, backed by the already scoped
        // adapter so it cannot address objects outside the random namespace.
        config(['filesystems.disks.restore-drill' => $file + ['stream_reads' => true, 'throw' => true]]);
        Storage::set('restore-drill', $this->originals);
        config([
            'files.disk' => 'restore-drill', 'app.debug' => false,
            'cache.default' => 'restore-drill-cache',
            'cache.stores.restore-drill-cache' => [
                'driver' => 'database', 'connection' => 'restore-drill-source', 'lock_connection' => 'restore-drill-source',
                'table' => 'cache', 'lock_table' => 'cache_locks',
            ],
            'cache.prefix' => 'restore-drill:'.$id,
            'queue.default' => 'restore-drill-queue',
            'queue.connections.restore-drill-queue' => [
                'driver' => 'database', 'connection' => 'restore-drill-source',
                'table' => 'jobs', 'queue' => 'restore-drill', 'retry_after' => 3900,
            ],
            'queue.backup_queue' => 'restore-drill', 'queue.failed.database' => 'restore-drill-source',
        ]);
    }

    /** @return array<string, mixed> */
    private function diskConfig(string $name): array
    {
        $c = config('filesystems.disks.'.$name);
        $this->require(is_array($c) && ($c['driver'] ?? null) === 's3'
            && ! empty($c['bucket']) && ! empty($c['key']) && ! empty($c['secret']) && ! empty($c['region'])
            && empty($c['url']) && empty($c['root']) && ($c['visibility'] ?? 'private') === 'private');

        return $c;
    }

    /** @param array<string, mixed> $config */
    private function scoped(array $config, string $kind): AwsS3V3Adapter
    {
        $storage = Storage::build(array_replace($config, ['root' => $this->prefix.'/'.$kind, 'throw' => true, 'stream_reads' => true]));
        $this->require($storage instanceof AwsS3V3Adapter);

        return $storage;
    }

    private function useSource(): void
    {
        DB::connectUsing('restore-drill-source', array_replace($this->databaseConfig, ['database' => $this->activeDatabase]));
        config(['database.connections.restore-drill-source' => array_replace($this->databaseConfig, ['database' => $this->activeDatabase])]);
        DB::setDefaultConnection('restore-drill-source');
        $this->require(DB::scalar('SELECT current_database()') === $this->activeDatabase);
        // Laravel can resolve the deployment cache before the drill has bound
        // its database. Replace both facade and repository to isolate locks.
        $cache = new CacheManager(app());
        Cache::swap($cache);
        $repository = $cache->store('restore-drill-cache');
        app()->instance('cache.store', $repository);
        $store = $repository->getStore();
        $queue = Queue::connection('restore-drill-queue');
        app()->forgetInstance('queue.failer');
        $this->require($store instanceof DatabaseStore && $store->getConnection() === DB::connection('restore-drill-source')
            && $queue instanceof DatabaseQueue && $queue->getDatabase() === DB::connection('restore-drill-source'));
    }

    private function useRestored(): void
    {
        DB::connectUsing('restore-drill-target', array_replace($this->databaseConfig, ['database' => $this->restoredDatabase]));
        DB::setDefaultConnection('restore-drill-target');
        $this->require(DB::scalar('SELECT current_database()') === $this->restoredDatabase);
    }

    private function seed(int $objects, int $bytes, #[SensitiveParameter] string $password, #[SensitiveParameter] string $recovery): void
    {
        $user = User::create(['name' => 'Synthetic recovery drill', 'email' => 'restore-drill@example.invalid',
            'email_verified_at' => now(), 'password' => bin2hex(random_bytes(32))]);
        $folder = SharedVault::forceCreate(['owner_id' => $user->id, 'kind' => 'folder']);
        DB::statement('CREATE TABLE drill_canaries (object_key text primary key, key_wrap text not null, nonce text not null, plaintext_sha256 text not null)');
        DB::statement('CREATE TABLE drill_writes (stage text primary key, committed_at timestamptz not null default clock_timestamp())');
        DB::statement('CREATE TABLE drill_background_writes (id bigint generated always as identity primary key,
            payload text not null, committed_at timestamptz not null default clock_timestamp())');
        $vaultKey = random_bytes(32);
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $passphraseKey = sodium_crypto_pwhash(32, $password, $salt, 3, 64 * 1048576, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $recoveryKey = sodium_crypto_generichash(sodium_hex2bin($recovery));
        $passphraseNonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $recoveryNonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        Vault::forceCreate([
            'user_id' => $user->id, 'salt' => base64_encode($salt), 'kdf_ops' => 3, 'kdf_mem' => 64 * 1048576,
            'wrap_nonce' => base64_encode($passphraseNonce), 'recovery_nonce' => base64_encode($recoveryNonce),
            'wrapped_vault_key' => base64_encode(sodium_crypto_secretbox($vaultKey, $passphraseNonce, $passphraseKey)),
            'wrapped_vault_key_recovery' => base64_encode(sodium_crypto_secretbox($vaultKey, $recoveryNonce, $recoveryKey)),
        ]);
        sodium_memzero($passphraseKey);
        sodium_memzero($recoveryKey);
        $modules = BlobRegistry::modules();
        for ($i = 0; $i < $objects; $i++) {
            $module = $modules[$i % count($modules)];
            $ref = (string) Str::uuid();
            $path = BlobRegistry::prefix($module).'/'.$ref;
            $plain = random_bytes(intdiv($bytes, $objects) + (int) ($i < $bytes % $objects));
            $key = random_bytes(32);
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            $cipher = $header;
            $chunks = str_split($plain, 4194304);
            foreach ($chunks as $index => $chunk) {
                $tag = $index === count($chunks) - 1
                    ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                $frame = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag);
                $cipher .= pack('V', strlen($frame)).$frame;
            }
            $this->require($this->originals->put($path, $cipher));
            $owner = $module === 'shared-folders'
                ? ['owner_id' => $user->id, 'vault_id' => $folder->id] : ['user_id' => $user->id];
            BlobRegistry::model($module)::create($owner + ['blob' => $ref, 'size' => strlen($cipher), 'created_at' => now()]);
            $this->inventory[$path] = ['size' => strlen($cipher), 'sha256' => hash('sha256', $cipher)];
            if ($i < count($modules)) {
                $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                DB::table('drill_canaries')->insert([
                    'object_key' => $path, 'key_wrap' => base64_encode(sodium_crypto_secretbox($key, $nonce, $vaultKey)),
                    'nonce' => base64_encode($nonce), 'plaintext_sha256' => hash('sha256', $plain),
                ]);
            }
            sodium_memzero($key);
            sodium_memzero($plain);
        }
        sodium_memzero($vaultKey);
    }

    private function backupJob(): BackupJob
    {
        $dest = BackupDestination::create(['name' => 'Synthetic drill', 'driver' => 's3', 'config' => []]);

        return BackupJob::create([
            'name' => 'Synthetic recovery drill', 'source' => 'all', 'mode' => 'archive',
            'backup_destination_id' => $dest->id, 'cron' => '* * * * *',
            'retention' => 2, 'encrypt' => true, 'enabled' => true, 'notify_channels' => [],
        ]);
    }

    /** @return list<BackupRun> */
    private function runBackup(BackupJob $job): array
    {
        $dispatch = $this->kernel->call('backups:run-due');
        $this->require($dispatch === 0, 'schedule dispatch'.(preg_match('/Skipping job #\d+: ([a-zA-Z0-9_]+)/', $this->kernel->output(), $m) ? ' '.$m[1] : ''));
        $this->require(DB::table('jobs')->where('queue', 'restore-drill')->count() === 1, 'isolated database reservation');
        // Resolve a fresh command so a worker registered during app startup
        // cannot carry the normal deployment's cache repository.
        $worker = app(WorkCommand::class);
        $worker->setLaravel(app());
        $this->require($worker->run(new ArrayInput([
            'connection' => 'restore-drill-queue', '--queue' => 'restore-drill',
            '--once' => true, '--sleep' => 0, '--tries' => 1,
        ]), new NullOutput) === 0, 'worker exit');
        $this->require(! DB::table('failed_jobs')->exists() && ! DB::table('jobs')->exists(), 'isolated queue drained');
        $batch = $job->runs()->latest('id')->value('batch_id');
        $this->require(is_string($batch) && $batch !== '', 'worker created a generation');
        $runs = $job->runs()->where('batch_id', $batch)->get()->all();
        $sources = array_map(fn (BackupRun $r) => $r->source, $runs);
        $this->require(count($sources) === count(BackupJob::SOURCES) && array_diff(BackupJob::SOURCES, $sources) === [], 'worker archived all sources');
        foreach ($runs as $run) {
            $this->require($run->status === 'success' && $run->verify_status === 'ok' && is_string($run->archive_sha256), 'worker verified '.$run->source);
        }

        return array_values($runs);
    }

    private function commitIncident(): float
    {
        $stamp = DB::selectOne("INSERT INTO drill_writes(stage) VALUES ('simulated-incident') RETURNING extract(epoch FROM committed_at) AS instant");
        $this->require(is_numeric($stamp?->instant));

        return (float) $stamp->instant;
    }

    /** @param array<string, true> $seen */
    private function restoreArchive(BackupRun $run, #[SensitiveParameter] string $passphrase, array &$seen): void
    {
        $this->require(in_array($run->source, BackupJob::SOURCES, true) && is_string($run->filename) && str_ends_with($run->filename, '.enc'));
        $file = $this->temporary.'/archive.enc';
        $output = $this->temporary.'/'.$run->source.($run->source === 'database' ? '.sql.gz' : '.tar.gz');
        $source = $this->archives->readStream($run->filename);
        $dest = fopen($file, 'xb');
        $this->require(is_resource($source) && is_resource($dest));
        try {
            $this->require(stream_copy_to_stream($source, $dest) === $run->bytes);
        } finally {
            fclose($source);
            fclose($dest);
        }
        $this->require(hash_file('sha256', $file) === $run->archive_sha256);
        try {
            app(ArchiveCipher::class)->decryptFile($file, $output, $passphrase);
            if ($run->source === 'database') {
                $this->restoreSql($output);
            } else {
                $this->restoreObjects($output, BlobRegistry::prefix($run->source).'/', $seen);
            }
        } finally {
            unlink($file);
            if (is_file($output)) {
                unlink($output);
            }
        }
    }

    /** @param array<string, true> $seen */
    private function restoreObjects(string $file, string $prefix, array &$seen): void
    {
        $zero = str_repeat("\0", 512);
        $tar = fopen('compress.zlib://'.$file, 'rb');
        $this->require(is_resource($tar), 'compressed tar stream');
        try {
            while (true) {
                $header = stream_get_contents($tar, 512);
                $this->require(is_string($header) && strlen($header) === 512, 'complete tar header');
                if ($header === $zero) {
                    $this->require(stream_get_contents($tar, 512) === $zero
                        && stream_get_contents($tar, 1) === '', 'tar terminator');

                    return;
                }
                $this->require(substr($header, 257, 8) === "ustar\0".'00'
                    && $header[156] === '0' && trim(substr($header, 345, 155), "\0") === '', 'regular USTAR blob');
                $key = rtrim(substr($header, 0, 100), "\0");
                $this->require(str_starts_with($key, $prefix) && ! isset($seen[$key]) && isset($this->inventory[$key]), 'expected tar object');
                $size = $this->inventory[$key]['size'];
                $checksum = array_sum(unpack('C*', substr_replace($header, '        ', 148, 8)));
                $this->require(substr($header, 124, 12) === sprintf("%011o\0", $size)
                    && substr($header, 148, 8) === sprintf("%06o\0 ", $checksum), 'tar size and checksum');
                $this->restoreObject($tar, $key, $size);
                $padding = (512 - $size % 512) % 512;
                if ($padding !== 0) {
                    $this->require(stream_get_contents($tar, $padding) === substr($zero, 0, $padding), 'tar padding');
                }
                $seen[$key] = true;
            }
        } finally {
            fclose($tar);
        }
    }

    /** @param resource $tar */
    private function restoreObject($tar, string $key, int $size): void
    {
        // The S3 uploader needs a seekable object stream. Only the current
        // entry is spooled, with PHP spilling to disk above 1 MiB.
        $object = fopen('php://temp/maxmemory:1048576', 'w+b');
        $this->require(is_resource($object), 'temporary object stream');
        try {
            $this->require(stream_copy_to_stream($tar, $object, $size) === $size
                && rewind($object) && $this->recovered->put($key, $object), 'restored object write');
        } finally {
            fclose($object);
        }
        $stream = $this->recovered->readStream($key);
        $this->require(is_resource($stream), 'restored object read');
        try {
            $hash = hash_init('sha256');
            $this->require(hash_update_stream($hash, $stream) === $size
                && hash_final($hash) === $this->inventory[$key]['sha256'], 'restored object bytes');
        } finally {
            fclose($stream);
        }
    }

    private function startBackgroundWrites(): Process
    {
        // psql executes each generated insert separately with autocommit. The
        // bounded delay keeps the committed write stream active during pg_dump
        // without adding traffic to any database other than the drill source.
        $sql = <<<'SQL'
        SELECT format('INSERT INTO drill_background_writes(payload) VALUES (%L); SELECT pg_sleep(0.2);', repeat('x', 1024))
        FROM generate_series(1, 120)
        \gexec
        SQL;
        $writer = $this->psql($this->activeDatabase, $sql, 90);
        $writer->start();
        try {
            for ($attempt = 0; $attempt < 50; $attempt++) {
                $this->require($writer->isRunning(), 'background writer starts');
                if (DB::table('drill_background_writes')->exists()) {
                    return $writer;
                }
                usleep(100000);
            }
            throw new RestoreDrillInvariant('background writer committed first record');
        } catch (Throwable $e) {
            $writer->stop(1);
            throw $e;
        }
    }

    private function restoreSql(string $file): void
    {
        $stream = fopen('compress.zlib://'.$file, 'rb');
        $this->require(is_resource($stream), 'compressed SQL stream');
        try {
            $this->require($this->psql($this->restoredDatabase, $stream, 900)->run() === 0, 'psql accepted the complete dump');
        } finally {
            fclose($stream);
        }
    }

    /** @param resource|string $input */
    private function psql(string $database, $input, int $timeout): Process
    {
        $this->require(in_array($database, [$this->activeDatabase, $this->restoredDatabase], true), 'isolated PostgreSQL target');
        $cmd = ['psql', '-X', '--set=ON_ERROR_STOP=1', '--no-password', '--file=-'];
        if ($database === $this->restoredDatabase) {
            $cmd[] = '--single-transaction';
        }
        foreach (['host', 'port', 'username'] as $key) {
            $value = $this->databaseConfig[$key] ?? null;
            if (filled($value) && is_scalar($value)) {
                $cmd[] = '--'.$key.'='.$value;
            }
        }
        $cmd[] = '--dbname='.$database;
        $env = ['PGPASSWORD' => (string) ($this->databaseConfig['password'] ?? '')];
        foreach (['sslmode', 'sslcert', 'sslkey', 'sslrootcert', 'sslcrl', 'channel_binding'] as $field) {
            if (filled($this->databaseConfig[$field] ?? null)) {
                $env['PG'.strtoupper(str_replace('_', '', $field))] = (string) $this->databaseConfig[$field];
            }
        }

        return (new Process($cmd, null, $env, $input, $timeout))->disableOutput();
    }

    private function checkLedger(): void
    {
        $seen = [];
        foreach (BlobRegistry::modules() as $module) {
            foreach (BlobRegistry::model($module)::query()->select('blob', 'size')->toBase()->cursor() as $row) {
                $key = BlobRegistry::prefix($module).'/'.$row->blob;
                $this->require(! isset($seen[$key]) && isset($this->inventory[$key]) && (int) $row->size === $this->inventory[$key]['size']);
                $seen[$key] = true;
            }
        }
        $this->require(count($seen) === count($this->inventory));
        $restored = [];
        foreach ($this->recovered->getDriver()->listContents('', true)->filter(fn ($entry) => $entry->isFile()) as $entry) {
            $key = $entry->path();
            $this->require(isset($seen[$key]) && ! isset($restored[$key]));
            $restored[$key] = true;
        }
        $this->require(count($restored) === count($seen));
    }

    private function checkVault(#[SensitiveParameter] string $credential, bool $isRecovery): void
    {
        $vault = Vault::query()->sole();
        $kek = $isRecovery
            ? sodium_crypto_generichash(sodium_hex2bin($credential))
            : sodium_crypto_pwhash(32, $credential, base64_decode($vault->salt, true), (int) $vault->kdf_ops,
                (int) $vault->kdf_mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $vk = sodium_crypto_secretbox_open(base64_decode($isRecovery ? $vault->wrapped_vault_key_recovery : $vault->wrapped_vault_key, true),
            base64_decode($isRecovery ? $vault->recovery_nonce : $vault->wrap_nonce, true), $kek);
        sodium_memzero($kek);
        $this->require(is_string($vk));
        try {
            $rows = DB::table('drill_canaries')->get();
            $this->require($rows->count() === count(BlobRegistry::modules()));
            foreach ($rows as $row) {
                $fk = sodium_crypto_secretbox_open(base64_decode($row->key_wrap, true), base64_decode($row->nonce, true), $vk);
                $this->require(is_string($fk));
                try {
                    $cipher = $this->recovered->get($row->object_key);
                    $this->require(is_string($cipher));
                    $offset = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
                    $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($cipher, 0, $offset), $fk);
                    $hash = hash_init('sha256');
                    while ($offset < strlen($cipher)) {
                        $length = unpack('V', substr($cipher, $offset, 4))[1];
                        $offset += 4;
                        $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, substr($cipher, $offset, $length));
                        $offset += $length;
                        $this->require(is_array($result) && $offset <= strlen($cipher));
                        [$plain, $tag] = $result;
                        $this->require(($offset === strlen($cipher) && $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL)
                            || ($offset < strlen($cipher) && $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE));
                        hash_update($hash, $plain);
                    }
                    $this->require(hash_final($hash) === $row->plaintext_sha256);
                } finally {
                    sodium_memzero($fk);
                }
            }
        } finally {
            sodium_memzero($vk);
        }
    }

    private function cleanup(bool $explicit = false): bool
    {
        $failed = [];
        foreach (['source' => $this->originals, 'recovered' => $this->recovered, 'archives' => $this->archiveDisk] as $name => $disk) {
            try {
                foreach ($disk->getDriver()->listContents('', true)->filter(fn ($entry) => $entry->isFile()) as $entry) {
                    $this->require($disk->delete($entry->path()));
                }
                // Failed uploads may have no object to list. Match the exact
                // scoped namespace even if the provider ignores the prefix.
                $prefix = $this->prefix.'/'.$name.'/';
                $bucket = $disk->getConfig()['bucket'];
                $client = $disk->getClient();
                foreach ($client->getPaginator('ListMultipartUploads', ['Bucket' => $bucket, 'Prefix' => $prefix])->search('Uploads[]') as $upload) {
                    if (is_array($upload) && is_string($upload['Key'] ?? null) && str_starts_with($upload['Key'], $prefix)
                        && is_string($upload['UploadId'] ?? null)) {
                        $client->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $upload['Key'], 'UploadId' => $upload['UploadId']]);
                    }
                }
                $this->require(! $disk->getDriver()->listContents('', true)->toArray());
            } catch (Throwable) {
                $failed[] = $name.' objects';
            }
        }
        DB::purge('restore-drill-source');
        DB::purge('restore-drill-target');
        foreach ([$this->activeDatabase, $this->restoredDatabase] as $database) {
            try {
                $this->admin->statement('DROP DATABASE IF EXISTS "'.$database.'"');
            } catch (Throwable) {
                $failed[] = $database;
            }
        }
        $temp = $explicit ? sys_get_temp_dir().'/ledgerline-cloud-restore-'.basename($this->prefix) : $this->temporary;
        if (is_dir($temp) && ! is_link($temp)) {
            foreach (['archive.enc', 'database.sql.gz', ...array_map(fn ($module) => $module.'.tar.gz', BlobRegistry::modules())] as $name) {
                if (is_file($temp.'/'.$name) && ! @unlink($temp.'/'.$name)) {
                    $failed[] = $name;
                }
            }
            if (! @rmdir($temp)) {
                $failed[] = 'temporary directory';
            }
        }
        $this->emit(['cleanup' => $failed === [] ? 'complete' : 'incomplete', 'namespace' => $this->prefix, 'failed' => $failed]);

        return $failed === [];
    }

    private function number(string $name, int $default, int $min, int $max): int
    {
        $raw = $this->options[$name] ?? (string) $default;
        $this->require(is_string($raw) && preg_match('/^[1-9][0-9]{0,8}$/D', $raw) === 1 && (int) $raw >= $min && (int) $raw <= $max);

        return (int) $raw;
    }

    private function peakRss(): ?int
    {
        if (! is_readable('/proc/self/status')) {
            return null;
        }
        $status = file_get_contents('/proc/self/status');

        return is_string($status) && preg_match('/^VmHWM:\s+(\d+) kB$/m', $status, $m) === 1
            ? 1024 * (int) $m[1] : null;
    }

    private function require(bool $valid, string $check = 'drill invariant'): void
    {
        if (! $valid) {
            throw new RestoreDrillInvariant($check);
        }
    }

    private function emit(array $record): void
    {
        echo json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
    }
}

final class RestoreDrillInvariant extends RuntimeException {}

exit((new CloudRestoreDrill($kernel, $options))->run());
