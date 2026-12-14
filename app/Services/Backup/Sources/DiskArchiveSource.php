<?php

declare(strict_types=1);

namespace App\Services\Backup\Sources;

use App\Services\Backup\BackupArtifact;
use App\Services\Backup\BackupFailure;
use App\Support\ArchiveName;
use App\Support\BlobStore;
use Generator;

/** Write regular USTAR entries directly from the blob disk, followed by two zero blocks. */
abstract class DiskArchiveSource implements BackupSource
{
    abstract protected function prefix(): string;

    /** @param  iterable<string, int>|null  $files */
    public function build(?iterable $files = null): BackupArtifact
    {
        return new BackupArtifact($this->tar($files), 'tar.gz');
    }

    /**
     * @param  iterable<string, int>|null  $files
     * @return Generator<int, string>
     */
    private function tar(?iterable $files): Generator
    {
        $disk = BlobStore::disk();
        $files ??= array_fill_keys($disk->allFiles($this->prefix()), null);
        $empty = true;
        foreach ($files as $file => $expected) {
            $empty = false;
            ArchiveName::safe('', $file);
            if (! str_starts_with($file, $this->prefix().'/')) {
                throw new BackupFailure('Unexpected archive entry prefix.');
            }
            $size = $expected ?? $disk->size($file);
            yield $this->header($file, $size);
            $read = $disk->readStream($file);
            if ($read === null) {
                throw new BackupFailure('Could not open source object.');
            }
            try {
                yield from BackupArtifact::read($read, $size);
            } finally {
                fclose($read);
            }
            if ($size % 512 !== 0) {
                yield str_repeat("\0", 512 - $size % 512);
            }
        }
        if ($empty) {
            yield $this->header('.ledgerline-empty', 0);
        }
        yield str_repeat("\0", 1024);
    }

    private function header(string $file, int $size): string
    {
        $prefix = '';
        if (strlen($file) > 100) {
            $split = strrpos(substr($file, 0, 156), '/');
            if ($split === false || strlen($file) - $split - 1 > 100) {
                throw new BackupFailure('Object name exceeds the tar path limit.');
            }
            $prefix = substr($file, 0, $split);
            $file = substr($file, $split + 1);
        }

        // GNU base-256 is needed for an individual object of 8 GiB or more.
        $length = $size < 8589934592 ? sprintf("%011o\0", $size) : "\x80\0\0\0".pack('J', $size);
        $header = pack('a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
            $file, '0000600', '0000000', '0000000', $length, sprintf('%011o', time()),
            '        ', '0', '', 'ustar', '00', '', '', '0000000', '0000000', $prefix, '');
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ord($header[$i]);
        }

        return substr_replace($header, sprintf("%06o\0 ", $sum), 148, 8);
    }
}
