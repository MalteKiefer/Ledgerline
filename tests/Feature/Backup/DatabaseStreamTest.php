<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Services\Backup\BackupFailure;
use App\Services\Backup\Sources\DatabaseSource;
use Illuminate\Support\Facades\Storage;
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
