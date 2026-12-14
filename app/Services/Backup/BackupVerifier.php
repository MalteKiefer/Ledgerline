<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Models\BackupRun;
use App\Support\Bytes;
use Carbon\Carbon;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use Throwable;

/** Verify stored bytes, authentication and archive structure without staging a copy. */
final class BackupVerifier
{
    public function __construct(
        private readonly BackupDestinationFactory $factory,
        private readonly ArchiveCipher $cipher,
    ) {}

    /**
     * @return array{ok: bool, message: string}
     */
    public function verify(BackupRun $run, ?string $passphrase): array
    {
        try {
            $result = $this->run($run, $passphrase);
        } catch (BackupFailure $e) {
            $result = ['ok' => false, 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            $result = ['ok' => false, 'message' => 'Verification failed ('.class_basename($e).').'];
        }

        $run->update([
            'verified_at' => Carbon::now(),
            'verify_status' => $result['ok'] ? 'ok' : 'failed',
            'verify_message' => $result['message'],
        ]);

        return $result;
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function run(BackupRun $run, ?string $passphrase): array
    {
        $job = $run->job;
        if ($run->status !== 'success' || $run->filename === null || $job === null || $job->destination === null) {
            return ['ok' => false, 'message' => 'This run has no stored archive to verify.'];
        }

        $fs = $this->factory->make($job->destination);

        // Folder mirror (files/gallery): confirm the objects are present.
        if (str_ends_with($run->filename, '/')) {
            return $this->verifyMirror($fs, $run->filename, $run->archive_sha256);
        }

        return $this->verifyArchive($fs, $run->filename, $run->archive_sha256, $passphrase);
    }

    /**
     * Verify the new object before marking the run successful or advancing retention.
     *
     * @param  (callable(): void)|null  $checkCancel
     * @return array{ok: true, message: string}
     */
    public function verifyArchive(Filesystem $fs, string $filename, ?string $digest, ?string $passphrase, ?callable $checkCancel = null): array
    {
        if (! $fs->fileExists($filename)) {
            throw new BackupFailure('The archive is missing from its destination.');
        }

        $encrypted = str_ends_with($filename, '.enc');
        if ($encrypted && ($passphrase === null || $passphrase === '')) {
            throw new BackupFailure('A passphrase is required to verify an encrypted archive.');
        }
        $stream = $fs->readStream($filename);
        try {
            $reader = new ArchiveReader($stream);
            $chunks = $encrypted ? $this->cipher->decrypt($reader, (string) $passphrase) : $reader->chunks();
            $summary = $this->inspect($chunks, $filename, $checkCancel);
            if ($digest !== null && ! hash_equals($digest, $reader->digest())) {
                throw new BackupFailure('Archive checksum mismatch.');
            }

            return ['ok' => true, 'message' => 'Verified '.Bytes::format($reader->bytes).'. '.$summary];
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  iterable<string>  $chunks
     * @param  (callable(): void)|null  $checkCancel
     */
    private function inspect(iterable $chunks, string $filename, ?callable $checkCancel): string
    {
        $decoder = inflate_init(ZLIB_ENCODING_GZIP);
        if ($decoder === false) {
            throw new BackupFailure('Could not initialize gzip.');
        }
        $sql = str_contains($filename, '.sql.gz');
        $compressed = $bytes = $tables = 0;
        $header = $tail = '';
        $nextCheck = time() + 2;
        foreach ($chunks as $chunk) {
            if ($checkCancel !== null && time() >= $nextCheck) {
                $checkCancel();
                $nextCheck = time() + 2;
            }
            // Limit the output of one inflate call even for highly compressible data.
            for ($offset = 0; $offset < strlen($chunk); $offset += 8192) {
                if (inflate_get_status($decoder) === ZLIB_STREAM_END) {
                    throw new BackupFailure('Trailing bytes after gzip stream.');
                }
                $input = substr($chunk, $offset, 8192);
                $compressed += strlen($input);
                $data = @inflate_add($decoder, $input);
                if ($data === false) {
                    throw new BackupFailure('Invalid gzip data.');
                }
                $bytes += strlen($data);
                if (strlen($header) < 512) {
                    $header .= substr($data, 0, 512 - strlen($header));
                }
                if ($sql) {
                    $window = $tail.$data;
                    $tables += substr_count($window, 'CREATE TABLE ');
                    $tail = substr($window, -12);
                } else {
                    $tail = strlen($data) >= 1024 ? substr($data, -1024) : substr($tail.$data, -1024);
                }
            }
        }
        if (inflate_get_status($decoder) !== ZLIB_STREAM_END || inflate_get_read_len($decoder) !== $compressed) {
            throw new BackupFailure('Incomplete or trailing gzip data.');
        }
        if ($sql && $tables > 0) {
            return sprintf('SQL dump: %s, %d table(s) detected.', Bytes::format($bytes), $tables);
        }
        if (str_contains($filename, '.sqlite.gz') && str_starts_with($header, "SQLite format 3\0")) {
            return 'SQLite image header verified.';
        }
        if (str_contains($filename, '.tar.gz') && substr($header, 257, 5) === 'ustar'
            && $bytes % 512 === 0 && $tail === str_repeat("\0", 1024)) {
            return 'Tar archive header and end blocks verified.';
        }

        throw new BackupFailure('Unrecognized or incomplete archive contents.');
    }

    /**
     * @param  (callable(): void)|null  $checkCancel
     * @return array{ok: true, message: string}
     */
    public function verifyMirror(Filesystem $fs, string $prefix, ?string $digest, ?callable $checkCancel = null): array
    {
        if ($digest === null) {
            throw new BackupFailure('No mirror inventory. Run a fresh backup before verification.');
        }
        $objects = new BackupIndex;
        $nextCheck = time() + 2;
        foreach ($fs->listContents(rtrim($prefix, '/'), true) as $item) {
            if ($checkCancel !== null && time() >= $nextCheck) {
                $checkCancel();
                $nextCheck = time() + 2;
            }
            if ($item instanceof FileAttributes && str_starts_with($item->path(), $prefix)) {
                $objects->add(substr($item->path(), strlen($prefix)), $item->fileSize() ?? $fs->fileSize($item->path()));
            }
        }
        $stream = $fs->readStream($prefix.'inventory-'.$digest.'.jsonl');
        $count = $bytes = 0;
        $hash = hash_init('sha256');
        try {
            $header = fgets($stream, 128);
            if ($header !== "Ledgerline mirror v1\n") {
                throw new BackupFailure('Invalid mirror inventory.');
            }
            hash_update($hash, $header);
            while (($line = fgets($stream, 1024)) !== false) {
                if ($checkCancel !== null && time() >= $nextCheck) {
                    $checkCancel();
                    $nextCheck = time() + 2;
                }
                hash_update($hash, $line);
                $entry = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
                if (! is_array($entry) || ! is_string($entry[0] ?? null) || ! is_int($entry[1] ?? null)
                    || $objects->size($entry[0]) !== $entry[1]) {
                    throw new BackupFailure('A required mirror object is missing or has the wrong size.');
                }
                $count++;
                $bytes += $entry[1];
            }
            if (! feof($stream) || ! hash_equals($digest, hash_final($hash))) {
                throw new BackupFailure('Mirror inventory checksum mismatch.');
            }
        } finally {
            fclose($stream);
        }

        return ['ok' => true, 'message' => sprintf('Verified mirror keys and sizes: %d object(s), %s.', $count, Bytes::format($bytes))];
    }
}
