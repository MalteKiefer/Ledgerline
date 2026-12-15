<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RunBackupJob;
use App\Jobs\VerifyBackups;
use App\Support\BlobStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

final class CheckCloud extends Command
{
    protected $signature = 'cloud:check {--probe : Connect to services and round trip a disposable object}';

    protected $description = 'Check the Ledgerline Cloud deployment profile without printing credentials';

    private static function secureUrl(mixed $url): bool
    {
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && filled($parts['host'] ?? null)
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment']);
    }

    public function handle(): int
    {
        $disk = config()->string('files.disk');
        $queue = config()->string('queue.default');
        $timeout = max((new RunBackupJob(0))->timeout, (new VerifyBackups)->timeout);
        if (config('database.redis.client') === 'predis' && ($queue === 'redis' || config('cache.default') === 'redis')) {
            $this->warn('Long backups may outlive idle Valkey connections. Use CACHE_STORE=database and QUEUE_CONNECTION=database on Cloud.');
        }
        if (! config('security.block_private_hosts')) {
            $this->warn('Private outbound integration targets are permitted. Review network egress before allowing this on Cloud.');
        }
        $endpoint = config("filesystems.disks.$disk.endpoint");
        $passphrase = config('backup.passphrase');
        $appKey = config('app.key');
        $checks = [
            'HTTPS and production mode' => app()->isProduction() && ! config('app.debug') && self::secureUrl(config('app.url')) && filled($appKey),
            'Secure shared sessions' => config('session.secure') && config('session.encrypt') && config('session.http_only') && in_array(config('session.same_site'), ['lax', 'strict'], true) && in_array(config('session.driver'), ['redis', 'database'], true),
            'Private S3 configuration' => BlobStore::hasPrivateBucket() && ($endpoint === null || self::secureUrl($endpoint)),
            'Shared cache' => in_array(config('cache.default'), ['redis', 'database'], true),
            'Queue visibility exceeds backup timeout' => in_array($queue, ['redis', 'database'], true) && config()->integer("queue.connections.$queue.retry_after") > $timeout,
            'PostgreSQL and backup runtime' => config('database.default') === 'pgsql' && extension_loaded('pdo_pgsql') && extension_loaded('pdo_sqlite') && extension_loaded('sodium') && extension_loaded('zlib') && function_exists('proc_open'),
            'External archive passphrase' => is_string($passphrase) && filled($passphrase) && $passphrase !== $appKey && ! in_array($passphrase, config()->array('app.previous_keys', []), true),
        ];
        $passed = true;
        foreach ($checks as $name => $ok) {
            $this->line(($ok ? 'OK ' : 'FAIL ').$name);
            $passed = $passed && $ok;
        }
        if (! $passed || ! $this->option('probe')) {
            return $passed ? self::SUCCESS : self::FAILURE;
        }
        $id = 'cloud-check/'.bin2hex(random_bytes(24));
        $step = 'PostgreSQL and pg_dump compatibility';
        try {
            $version = DB::scalar('show server_version_num');
            $dump = (new Process(['pg_dump', '--version']))->mustRun()->getOutput();
            if (! is_numeric($version) || ! preg_match('/PostgreSQL\) (\d+)/', $dump, $m) || (int) $m[1] < intdiv((int) $version, 10000)) {
                throw new \RuntimeException;
            }
            $this->line("OK $step");
            $step = 'Cache lock and queue access';
            $lock = Cache::lock($id, 30);
            if (! $lock->get() || ! $lock->release()) {
                throw new \RuntimeException;
            }
            Queue::size();
            $backup = config('queue.backup_queue');
            if (is_string($backup) && $backup !== '') {
                Queue::size($backup);
            }
            $this->line("OK $step");
            $step = 'S3 write, stream, compare and delete';
            $storage = Storage::disk($disk);
            $bytes = random_bytes(65536);
            if (! $storage->put($id, $bytes)) {
                throw new \RuntimeException;
            }
            try {
                $stream = $storage->readStream($id);
                if (! is_resource($stream)) {
                    throw new \RuntimeException;
                }
                try {
                    if (stream_get_contents($stream) !== $bytes) {
                        throw new \RuntimeException;
                    }
                } finally {
                    fclose($stream);
                }
            } finally {
                if (! $storage->delete($id)) {
                    throw new \RuntimeException;
                }
            }
            $this->line("OK $step");
        } catch (Throwable) {
            $this->error("FAIL $step");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
