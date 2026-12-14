<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Services\Backup\BackupFailure;
use App\Services\Backup\Sources\FilesSource;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DiskArchiveSourceTest extends TestCase
{
    public function test_it_streams_regular_tar_entries_without_a_work_directory(): void
    {
        $disk = Storage::fake('files');
        config(['files.disk' => 'files']);
        $disk->put('files/a.bin', 'hello');
        $disk->put('files/sub/b.bin', 'world');

        $artifact = (new FilesSource)->build();
        $this->assertSame('tar.gz', $artifact->extension);
        $tar = gzdecode(implode('', iterator_to_array($artifact->chunks(), false)));
        $this->assertSame('files/a.bin', rtrim(substr($tar, 0, 100), "\0"));
        $this->assertSame('hello', substr($tar, 512, 5));
        $this->assertSame('files/sub/b.bin', rtrim(substr($tar, 1024, 100), "\0"));
        $this->assertSame('world', substr($tar, 1536, 5));
        $this->assertSame(str_repeat("\0", 1024), substr($tar, -1024));
    }

    public function test_an_empty_source_still_produces_a_valid_archive(): void
    {
        Storage::fake('files');
        config(['files.disk' => 'files']);
        $artifact = (new FilesSource)->build();
        $tar = gzdecode(implode('', iterator_to_array($artifact->chunks(), false)));
        $this->assertStringStartsWith('.ledgerline-empty', $tar);
        $this->assertSame(1536, strlen($tar));
    }

    public function test_a_short_source_object_aborts_compression(): void
    {
        $disk = Storage::fake('files');
        config(['files.disk' => 'files']);
        $disk->put('files/short', 'x');
        $this->expectException(BackupFailure::class);
        iterator_to_array((new FilesSource)->build(['files/short' => 17])->chunks());
    }
}
