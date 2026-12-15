<?php

declare(strict_types=1);

namespace App\Services\Backup\Sources;

use App\Services\Backup\BackupArtifact;
use App\Services\Backup\BackupFailure;
use Closure;
use Generator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DatabaseSource implements BackupSource
{
    private const TRANSIENT_TRANSFER_TABLES = [
        'account_transfer_objects', 'account_transfer_runs', 'public_share_staged_blobs', 'public_share_handoffs',
        'shared_vault_ownership_offers',
    ];

    public function build(): BackupArtifact
    {
        $config = $this->dumpConnection();

        return ($config['driver'] ?? null) === 'sqlite'
            ? new BackupArtifact($this->streamSqliteSnapshot($config), 'sqlite.gz')
            : $this->artifact($config);
    }

    /**
     * Inspect the ownership ledgers and stream the dump from the same commit
     * boundary. Keep the primary connection free for progress and cancellation.
     *
     * @template T
     *
     * @param  Closure(ConnectionInterface, BackupArtifact): T  $consume
     * @return T
     */
    public function withSnapshot(Closure $consume)
    {
        $config = $this->dumpConnection();
        if (($config['driver'] ?? null) === 'sqlite') {
            return $this->withSqliteSnapshot($config, $consume);
        }
        if (($config['driver'] ?? null) !== 'pgsql') {
            throw new BackupFailure('Coherent all-source backups require PostgreSQL or SQLite.');
        }

        $snapshot = DB::connectUsing('backup-snapshot', $config);
        try {
            return $snapshot->transaction(function () use ($snapshot, $config, $consume) {
                $snapshot->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $id = $snapshot->scalar('SELECT pg_export_snapshot()');
                if (! is_string($id) || $id === '') {
                    throw new BackupFailure('Could not export the database snapshot.');
                }

                return $consume($snapshot, $this->artifact($config, $id));
            });
        } finally {
            DB::purge('backup-snapshot');
        }
    }

    /**
     * @template T
     *
     * @param  array<string, mixed>  $config
     * @param  Closure(ConnectionInterface, BackupArtifact): T  $consume
     * @return T
     */
    private function withSqliteSnapshot(array $config, Closure $consume)
    {
        $copy = $this->sqliteSnapshot($config);
        [$snapshot, $path] = $copy->current();

        return $consume($snapshot, new BackupArtifact($this->sqlite($path), 'sqlite.gz'));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return Generator<int, string>
     */
    private function streamSqliteSnapshot(array $config): Generator
    {
        foreach ($this->sqliteSnapshot($config) as [, $path]) {
            yield from $this->sqlite($path);
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return Generator<int, array{ConnectionInterface, string}>
     */
    private function sqliteSnapshot(array $config): Generator
    {
        $database = $config['database'] ?? null;
        if (! is_string($database) || ! is_file($database)) {
            throw new BackupFailure('SQLite database file not found.');
        }

        $path = tempnam(sys_get_temp_dir(), 'ledgerline-db-');
        if ($path === false) {
            throw new BackupFailure('Could not allocate a SQLite snapshot.');
        }
        try {
            // VACUUM INTO includes committed WAL data as well as the main file.
            $source = DB::connectUsing('backup-source', $config);
            try {
                $source->statement('VACUUM INTO ?', [$path]);
            } finally {
                DB::purge('backup-source');
            }
            $config = array_replace(array_diff_key($config, array_flip(['url', 'read', 'write'])), [
                'database' => $path,
                'journal_mode' => 'delete',
            ]);
            $snapshot = DB::connectUsing('backup-snapshot', $config);
            try {
                // Pending ciphertext is absent from the ownership snapshot. Keep
                // the staging schema, but prevent restoring stale run state.
                $snapshot->statement('PRAGMA secure_delete = ON');
                $schema = Schema::connection('backup-snapshot');
                $snapshot->transaction(function () use ($snapshot, $schema): void {
                    foreach (self::TRANSIENT_TRANSFER_TABLES as $table) {
                        if ($schema->hasTable($table)) {
                            $snapshot->table($table)->delete();
                        }
                    }
                });

                yield [$snapshot, $path];
            } finally {
                DB::purge('backup-snapshot');
            }
        } finally {
            unlink($path);
        }
    }

    /** @return array<string, mixed> */
    private function dumpConnection(): array
    {
        $name = config('database.default');
        $config = $this->connection(is_string($name) ? $name : '');
        if (($config['driver'] ?? null) === 'pgsql' && $name === 'pgsql' && config('database.connections.pgsql-unpooled') !== null) {
            $config = $this->connection('pgsql-unpooled');
            if (($config['driver'] ?? null) !== 'pgsql') {
                throw new BackupFailure('Invalid unpooled PostgreSQL connection.');
            }
        }

        return $config;
    }

    /** @param  array<string, mixed>  $config */
    private function artifact(array $config, ?string $snapshot = null): BackupArtifact
    {
        $driver = $config['driver'] ?? null;
        $database = $config['database'] ?? null;
        if (! is_string($database) || $database === '') {
            throw new BackupFailure('Missing database name.');
        }
        if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            throw new BackupFailure('Unsupported database driver.');
        }

        $pg = $driver === 'pgsql';
        $command = $pg ? ['pg_dump', '--no-owner', '--no-acl', '--no-password'] : ['mysqldump', '--single-transaction', '--quick'];
        $definitions = [];
        $prefix = is_string($config['prefix'] ?? null) ? $config['prefix'] : '';
        if ($pg) {
            foreach (self::TRANSIENT_TRANSFER_TABLES as $table) {
                $command[] = '--exclude-table-data=*."'.str_replace('"', '""', $prefix.$table).'"';
            }
        } else {
            // MySQL's dump client cannot omit the data without omitting the
            // table. Append only the transient tables' definitions afterwards.
            foreach (self::TRANSIENT_TRANSFER_TABLES as $table) {
                $command[] = '--ignore-table='.$database.'.'.$prefix.$table;
            }
            $definitions = $this->mysqlTransferSchemas($config, $prefix);
            if (is_string($config['unix_socket'] ?? null) && $config['unix_socket'] !== '') {
                $command[] = '--protocol=SOCKET';
                $command[] = '--socket='.$config['unix_socket'];
            }
        }
        foreach (['host' => 'host', 'port' => 'port', 'username' => $pg ? 'username' : 'user'] as $field => $flag) {
            $value = $config[$field] ?? null;
            if (is_scalar($value) && (string) $value !== '') {
                $command[] = '--'.$flag.'='.$value;
            }
        }
        if ($snapshot !== null) {
            $command[] = '--snapshot='.$snapshot;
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

        $contents = $this->dump($command, $env);

        return new BackupArtifact($definitions === [] ? $contents : $this->withEmptyTransferSchema($contents, $definitions), 'sql.gz');
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, string>
     */
    private function mysqlTransferSchemas(#[\SensitiveParameter] array $config, string $prefix): array
    {
        $config = array_diff_key($config, array_flip(['url', 'read', 'write']));
        $source = DB::connectUsing('backup-schema', $config);
        try {
            $schema = Schema::connection('backup-schema');
            $definitions = [];
            foreach (array_reverse(self::TRANSIENT_TRANSFER_TABLES) as $table) {
                if (! $schema->hasTable($table)) {
                    continue;
                }
                $name = '`'.str_replace('`', '``', $prefix.$table).'`';
                $result = $source->selectOne('SHOW CREATE TABLE '.$name);
                $definition = is_object($result) ? ($result->{'Create Table'} ?? null) : null;
                if (! is_string($definition) || $definition === '') {
                    throw new BackupFailure('Could not read the transfer table definition.');
                }
                $definitions[$name] = $definition;
            }

            return $definitions;
        } finally {
            DB::purge('backup-schema');
        }
    }

    /**
     * @param  Generator<int, string>  $contents
     * @param  array<string, string>  $definitions
     * @return Generator<int, string>
     */
    private function withEmptyTransferSchema(Generator $contents, array $definitions): Generator
    {
        yield from $contents;
        foreach (array_reverse(array_keys($definitions)) as $table) {
            yield "\nDROP TABLE IF EXISTS ".$table.";\n";
        }
        foreach ($definitions as $definition) {
            yield $definition.";\n";
        }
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
