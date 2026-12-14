<?php

declare(strict_types=1);

namespace App\Services\Backup;

use Generator;
use GuzzleHttp\Psr7\StreamWrapper;
use GuzzleHttp\Psr7\Utils;
use League\Flysystem\Filesystem;
use Throwable;

final class ArchiveUpload
{
    private bool $finished = false;

    private ?Throwable $error = null;

    /**
     * @param  iterable<string>  $chunks
     * @param  callable():void  $checkCancel
     * @return array{int, string}
     */
    public static function send(Filesystem $fs, string $path, iterable $chunks, callable $checkCancel): array
    {
        $bytes = 0;
        $hash = hash_init('sha256');
        $state = new self;
        $stream = (static function () use ($chunks, $checkCancel, $hash, &$bytes, $state): Generator {
            $nextCheck = time() + 2;
            try {
                foreach ($chunks as $chunk) {
                    if (time() >= $nextCheck) {
                        $checkCancel();
                        $nextCheck = time() + 2;
                    }
                    hash_update($hash, $chunk);
                    $bytes += strlen($chunk);
                    yield $chunk;
                }
                // The caller already checks at completion and between batches
                // of small mirror objects. Avoid a database query per file.
                $state->finished = true;
            } catch (Throwable $e) {
                // Some PHP stream wrappers convert exceptions to a short read.
                $state->error = $e;
                throw $e;
            }
        })();

        if ($fs instanceof BucketFilesystem) {
            $fs->upload($path, $stream);
        } else {
            $handle = StreamWrapper::getResource(Utils::streamFor($stream));
            try {
                $fs->writeStream($path, $handle);
                if (! $state->finished || $fs->fileSize($path) !== $bytes) {
                    throw new BackupFailure('Archive transfer incomplete.');
                }
            } catch (Throwable $e) {
                try {
                    $fs->delete($path);
                } catch (Throwable) {
                    // Preserve the original failure.
                }
                throw $state->error ?? $e;
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        }

        return [$bytes, hash_final($hash)];
    }
}
