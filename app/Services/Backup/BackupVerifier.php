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
            return $this->verifyMirror($fs, $run->filename, $run->bytes);
        }

        if (! $fs->fileExists($run->filename)) {
            return ['ok' => false, 'message' => 'The archive is missing from its destination.'];
        }

        $encrypted = str_ends_with($run->filename, '.enc');
        if ($encrypted && ($passphrase === null || $passphrase === '')) {
            throw new BackupFailure('A passphrase is required to verify an encrypted archive.');
        }
        $stream = $fs->readStream($run->filename);
        try {
            $reader = new ArchiveReader($stream);
            $chunks = $encrypted ? $this->cipher->decrypt($reader, (string) $passphrase) : $reader->chunks();
            $summary = $this->inspect($chunks, $run->filename);
            if ($run->archive_sha256 !== null && ! hash_equals($run->archive_sha256, $reader->digest())) {
                throw new BackupFailure('Archive checksum mismatch.');
            }

            return ['ok' => true, 'message' => 'Verified '.Bytes::format($reader->bytes).'. '.$summary];
        } finally {
            fclose($stream);
        }
    }

    /** @param  iterable<string>  $chunks */
    private function inspect(iterable $chunks, string $filename): string
    {
        $decoder = inflate_init(ZLIB_ENCODING_GZIP);
        if ($decoder === false) {
            throw new BackupFailure('Could not initialize gzip.');
        }
        $sql = str_contains($filename, '.sql.gz');
        $compressed = $bytes = $tables = 0;
        $header = $tail = '';
        foreach ($chunks as $chunk) {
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
     * @param  Filesystem  $fs
     * @return array{ok: bool, message: string}
     */
    private function verifyMirror($fs, string $prefix, ?int $expectedBytes): array
    {
        $count = 0;
        $bytes = 0;
        foreach ($fs->listContents(rtrim($prefix, '/'), true) as $item) {
            if ($item instanceof FileAttributes) {
                $count++;
                $bytes += (int) ($item->fileSize() ?? 0);
            }
        }

        // A delta may still include deleted objects until the next full reconcile.
        if ($expectedBytes !== null && $bytes < $expectedBytes) {
            return ['ok' => false, 'message' => 'Mirror contains fewer bytes than the backed-up ledger.'];
        }
        if ($expectedBytes === 0 && $count === 0) {
            return ['ok' => true, 'message' => 'No objects were expected for this source.'];
        }

        return $count > 0
            ? ['ok' => true, 'message' => sprintf('Mirror present: %d object(s), %s.', $count, Bytes::format($bytes))]
            : ['ok' => false, 'message' => 'The mirror folder is empty or missing.'];
    }
}
