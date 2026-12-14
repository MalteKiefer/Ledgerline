<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Services\Backup\BackupArtifact;
use App\Services\Backup\BackupFailure;
use App\Services\Backup\Sources\DatabaseSource;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Storage;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DatabaseStreamTest extends TestCase
{
    public function test_pg_dump_uses_unpooled_url_and_ssl_without_password_in_argv(): void
    {
        $contents = $this->dump(<<<'SH'
            test "$PGPASSWORD" = 'test@pass' || exit 1
            test "$PGSSLMODE" = 'verify-full' || exit 2
            printf '%s\n' "$@"
            SH);
        $this->assertStringContainsString('--host=direct.example.test', $contents);
        $this->assertStringContainsString('--port=5433', $contents);
        $this->assertStringContainsString('--username=worker', $contents);
        $this->assertStringContainsString('--exclude-table-data=*.account_transfer_objects', $contents);
        $this->assertStringContainsString('--exclude-table-data=*.account_transfer_runs', $contents);
        $this->assertStringContainsString('ledger', $contents);
        $this->assertStringNotContainsString('pass@', $contents);
        $this->assertStringNotContainsString('test@pass', $contents);
    }

    public function test_a_failed_dump_after_output_cannot_be_finalized(): void
    {
        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('Database dump failed');
        $this->dump("echo 'CREATE TABLE partial();'\nexit 1");
    }

    public static function sqliteBackupModes(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('sqliteBackupModes')]
    public function test_sqlite_backup_excludes_transfer_leases_without_touching_the_source(bool $coordinated): void
    {
        $disk = Storage::fake('backup-source-db');
        $source = $disk->path('source.sqlite');
        $db = new PDO('sqlite:'.$source);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE store_history (data TEXT NOT NULL)');
        $db->exec('CREATE TABLE account_transfer_runs (id TEXT PRIMARY KEY, completed_at TEXT)');
        $db->exec('CREATE TABLE account_transfer_objects (blob TEXT PRIMARY KEY, run_id TEXT REFERENCES account_transfer_runs(id))');
        $db->exec("INSERT INTO store_history VALUES ('owned and restorable')");
        $db->exec("INSERT INTO account_transfer_runs VALUES ('pending-lease-canary', NULL), ('completed-receipt-canary', '2026-01-01')");
        $db->exec("INSERT INTO account_transfer_objects VALUES ('staged-ciphertext-canary', 'pending-lease-canary')");
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => $source, 'journal_mode' => 'wal'],
        ]);

        $backup = new DatabaseSource;
        $decode = static fn (BackupArtifact $artifact): string => gzdecode(implode('', iterator_to_array($artifact->chunks(), false)));
        $contents = $coordinated
            ? $backup->withSnapshot(static fn (ConnectionInterface $copy, BackupArtifact $artifact): string => $decode($artifact))
            : $decode($backup->build());
        $this->assertFalse(str_contains($contents, 'pending-lease-canary'));
        $this->assertFalse(str_contains($contents, 'completed-receipt-canary'));
        $this->assertFalse(str_contains($contents, 'staged-ciphertext-canary'));
        $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM account_transfer_runs')->fetchColumn());
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM account_transfer_objects')->fetchColumn());

        $disk->put('restored.sqlite', $contents);
        $restored = new PDO('sqlite:'.$disk->path('restored.sqlite'));
        $this->assertSame('owned and restorable', $restored->query('SELECT data FROM store_history')->fetchColumn());
        $this->assertSame(0, (int) $restored->query('SELECT COUNT(*) FROM account_transfer_runs')->fetchColumn());
        $this->assertSame(0, (int) $restored->query('SELECT COUNT(*) FROM account_transfer_objects')->fetchColumn());
    }

    private function dump(string $script): string
    {
        $disk = Storage::fake('dump-tools');
        $disk->put('pg_dump', "#!/bin/sh\n".$script."\n");
        chmod($disk->path('pg_dump'), 0700);
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => ['driver' => 'pgsql', 'host' => 'pool.example.test'],
            'database.connections.pgsql-unpooled' => ['url' => 'postgresql://worker:test%40pass@direct.example.test:5433/ledger?sslmode=verify-full'],
        ]);
        $path = getenv('PATH');
        putenv('PATH='.$disk->path(''));
        try {
            $chunks = (new DatabaseSource)->build()->chunks();

            return gzdecode(implode('', iterator_to_array($chunks, false)));
        } finally {
            putenv($path === false ? 'PATH' : 'PATH='.$path);
        }
    }
}
