<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Services\Backup\BackupArtifact;
use App\Services\Backup\BackupFailure;
use App\Services\Backup\Sources\DatabaseSource;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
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
        $this->assertStringContainsString('--exclude-table-data=*."account_transfer_objects"', $contents);
        $this->assertStringContainsString('--exclude-table-data=*."account_transfer_runs"', $contents);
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

    public function test_mysql_dump_recreates_empty_prefixed_transfer_tables(): void
    {
        $runs = 'll_account_transfer_runs';
        $objects = 'll_account_transfer_objects';
        $config = [
            'driver' => 'mysql', 'host' => 'direct.example.test', 'username' => 'worker',
            'password' => 'test-only-password', 'database' => 'ledger', 'prefix' => 'll_',
        ];
        $source = Mockery::mock(Connection::class);
        $source->shouldReceive('selectOne')->once()->with('SHOW CREATE TABLE `'.$runs.'`')
            ->andReturn((object) ['Create Table' => 'CREATE TABLE `'.$runs.'` (id VARCHAR(64) PRIMARY KEY)']);
        $source->shouldReceive('selectOne')->once()->with('SHOW CREATE TABLE `'.$objects.'`')
            ->andReturn((object) ['Create Table' => 'CREATE TABLE `'.$objects.'` (run_id VARCHAR(64) REFERENCES `'.$runs.'`(id))']);
        DB::shouldReceive('connectUsing')->once()->with('backup-schema', $config)->andReturn($source);
        DB::shouldReceive('purge')->once()->with('backup-schema');
        $schema = Mockery::mock(Builder::class);
        $schema->shouldReceive('hasTable')->once()->with('account_transfer_runs')->andReturnTrue();
        $schema->shouldReceive('hasTable')->once()->with('account_transfer_objects')->andReturnTrue();
        $schema->shouldReceive('hasTable')->once()->with('public_share_handoffs')->andReturnFalse();
        $schema->shouldReceive('hasTable')->once()->with('public_share_staged_blobs')->andReturnFalse();
        $schema->shouldReceive('hasTable')->once()->with('shared_vault_ownership_offers')->andReturnFalse();
        DB::shouldReceive('connection')->once()->with('backup-schema')->andReturn($source);
        $source->shouldReceive('getSchemaBuilder')->once()->andReturn($schema);

        $contents = $this->dump(<<<'SH'
            test "$MYSQL_PWD" = 'test-only-password' || exit 1
            for arg in "$@"; do
                case "$arg" in
                    --ignore-table=ledger.ll_account_transfer_runs) runs=yes ;;
                    --ignore-table=ledger.ll_account_transfer_objects) objects=yes ;;
                    *test-only-password*) exit 2 ;;
                esac
            done
            test "$runs$objects" = yesyes || exit 3
            echo "CREATE TABLE history (ciphertext TEXT); INSERT INTO history VALUES ('published');"
            SH, 'mysqldump', ['database.default' => 'mysql', 'database.connections.mysql' => $config]);

        $target = new PDO('sqlite::memory:');
        $target->exec('PRAGMA foreign_keys = ON');
        $target->exec("CREATE TABLE `$runs` (id VARCHAR(64) PRIMARY KEY)");
        $target->exec("CREATE TABLE `$objects` (run_id VARCHAR(64) REFERENCES `$runs`(id))");
        $target->exec("INSERT INTO `$runs` VALUES ('stale')");
        $target->exec("INSERT INTO `$objects` VALUES ('stale')");
        $target->exec($contents);
        $this->assertSame('published', $target->query('SELECT ciphertext FROM history')->fetchColumn());
        $this->assertSame(0, (int) $target->query("SELECT COUNT(*) FROM `$runs`")->fetchColumn());
        $this->assertSame(0, (int) $target->query("SELECT COUNT(*) FROM `$objects`")->fetchColumn());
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
        $db->exec('CREATE TABLE public_share_handoffs (id TEXT PRIMARY KEY)');
        $db->exec('CREATE TABLE public_share_staged_blobs (blob TEXT PRIMARY KEY, handoff_id TEXT REFERENCES public_share_handoffs(id))');
        $db->exec('CREATE TABLE public_share_blob_bindings (blob TEXT PRIMARY KEY)');
        $db->exec('CREATE TABLE shared_vault_ownership_offers (id TEXT PRIMARY KEY)');
        $db->exec("INSERT INTO store_history VALUES ('owned and restorable')");
        $db->exec("INSERT INTO account_transfer_runs VALUES ('pending-lease-canary', NULL), ('completed-receipt-canary', '2026-01-01')");
        $db->exec("INSERT INTO account_transfer_objects VALUES ('staged-ciphertext-canary', 'pending-lease-canary')");
        $db->exec("INSERT INTO public_share_handoffs VALUES ('unaccepted-link-canary')");
        $db->exec("INSERT INTO public_share_staged_blobs VALUES ('unpublished-link-object-canary', 'unaccepted-link-canary')");
        $db->exec("INSERT INTO public_share_blob_bindings VALUES ('published-link-object')");
        $db->exec("INSERT INTO shared_vault_ownership_offers VALUES ('shared-owner-offer-canary')");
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
        $this->assertFalse(str_contains($contents, 'unaccepted-link-canary'));
        $this->assertFalse(str_contains($contents, 'unpublished-link-object-canary'));
        $this->assertFalse(str_contains($contents, 'shared-owner-offer-canary'));
        $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM account_transfer_runs')->fetchColumn());
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM account_transfer_objects')->fetchColumn());

        $disk->put('restored.sqlite', $contents);
        $restored = new PDO('sqlite:'.$disk->path('restored.sqlite'));
        $this->assertSame('owned and restorable', $restored->query('SELECT data FROM store_history')->fetchColumn());
        $this->assertSame(0, (int) $restored->query('SELECT COUNT(*) FROM account_transfer_runs')->fetchColumn());
        $this->assertSame(0, (int) $restored->query('SELECT COUNT(*) FROM account_transfer_objects')->fetchColumn());
        $this->assertSame(0, (int) $restored->query('SELECT COUNT(*) FROM public_share_handoffs')->fetchColumn());
        $this->assertSame(0, (int) $restored->query('SELECT COUNT(*) FROM public_share_staged_blobs')->fetchColumn());
        $this->assertSame('published-link-object', $restored->query('SELECT blob FROM public_share_blob_bindings')->fetchColumn());
        $this->assertSame(0, (int) $restored->query('SELECT COUNT(*) FROM shared_vault_ownership_offers')->fetchColumn());
    }

    private function dump(string $script, string $binary = 'pg_dump', array $connection = []): string
    {
        $disk = Storage::fake('dump-tools');
        $disk->put($binary, "#!/bin/sh\n".$script."\n");
        chmod($disk->path($binary), 0700);
        config($connection + [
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
