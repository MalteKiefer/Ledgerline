<?php

declare(strict_types=1);

namespace App\Services\Backup\Sources;

use App\Services\Backup\BackupArtifact;
use App\Services\Backup\BackupFailure;
use Generator;
use Illuminate\Support\ConfigurationUrlParser;

final class DatabaseSource implements BackupSource
{
    public function build(): BackupArtifact
    {
        $name = config('database.default');
        $config = $this->connection(is_string($name) ? $name : '');
        $driver = $config['driver'] ?? null;
        if ($driver === 'pgsql' && $name === 'pgsql' && config('database.connections.pgsql-unpooled') !== null) {
            $config = $this->connection('pgsql-unpooled');
            if (($config['driver'] ?? null) !== 'pgsql') {
                throw new BackupFailure('Invalid unpooled PostgreSQL connection.');
            }
        }
        $database = $config['database'] ?? null;
        if (! is_string($database) || $database === '') {
            throw new BackupFailure('Missing database name.');
        }
        if ($driver === 'sqlite') {
            return new BackupArtifact($this->sqlite($database), 'sqlite.gz');
        }
        if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            throw new BackupFailure('Unsupported database driver.');
        }

        $pg = $driver === 'pgsql';
        $command = $pg ? ['pg_dump', '--no-owner', '--no-acl', '--no-password'] : ['mysqldump', '--single-transaction', '--quick'];
        foreach (['host' => 'host', 'port' => 'port', 'username' => $pg ? 'username' : 'user'] as $field => $flag) {
            $value = $config[$field] ?? null;
            if (is_scalar($value) && (string) $value !== '') {
                $command[] = '--'.$flag.'='.$value;
            }
        }
        $command[] = '--';
        $command[] = $database;
        $password = $config['password'] ?? '';
        $env = [$pg ? 'PGPASSWORD' : 'MYSQL_PWD' => is_string($password) ? $password : ''];
        if ($pg) {
            foreach (['sslmode', 'sslcert', 'sslkey', 'sslrootcert', 'sslcrl', 'channel_binding'] as $setting) {
                if (is_string($config[$setting] ?? null) && $config[$setting] !== '') {
                    $env['PG'.strtoupper(str_replace('_', '', $setting))] = $config[$setting];
                }
            }
        }

        return new BackupArtifact($this->dump($command, $env), 'sql.gz');
    }

    /** @return array<string, mixed> */
    private function connection(string $name): array
    {
        $raw = config('database.connections.'.$name);
        if (! is_array($raw) && ! is_string($raw)) {
            throw new BackupFailure('Invalid database configuration.');
        }

        return (new ConfigurationUrlParser)->parseConfiguration(is_array($raw)
            ? array_filter($raw, 'is_string', ARRAY_FILTER_USE_KEY)
            : $raw);
    }

    /** @return Generator<int, string> */
    private function sqlite(string $path): Generator
    {
        $in = is_file($path) ? fopen($path, 'rb') : false;
        if ($in === false) {
            throw new BackupFailure('SQLite database file not found.');
        }
        try {
            yield from BackupArtifact::read($in);
        } finally {
            fclose($in);
        }
    }

    /**
     * Direct argv execution, no shell and no password on the command line.
     * Drain stdout with backpressure. Driver stderr may include credentials.
     *
     * @param  array<string, string>  $env
     * @param  list<string>  $command
     * @return Generator<int, string>
     */
    private function dump(array $command, #[\SensitiveParameter] array $env): Generator
    {
        $process = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes, null, $env + ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin']);
        if (! is_resource($process)) {
            throw new BackupFailure('Could not start the database dump.');
        }
        $finished = false;
        $bytes = 0;
        try {
            foreach (BackupArtifact::read($pipes[1]) as $chunk) {
                $bytes += strlen($chunk);
                yield $chunk;
            }
            $finished = true;
        } finally {
            fclose($pipes[1]);
            if (! $finished) {
                proc_terminate($process);
            }
            $exit = proc_close($process);
        }
        if ($exit !== 0 || $bytes === 0) {
            throw new BackupFailure('Database dump failed. Check client tools and database access.');
        }
    }
}
