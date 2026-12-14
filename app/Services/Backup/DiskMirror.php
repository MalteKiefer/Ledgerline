<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Support\BlobStore;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;

/**
 * Incrementally mirrors a prefix of the files disk to a backup destination.
 *
 * Stored file blobs are immutable (their name is content-addressed) and
 * already client-side encrypted, so there is nothing to archive or compress:
 * this uploads only objects the destination is missing and removes objects that
 * no longer exist at the source. Server-to-server streaming, no local staging.
 */
class DiskMirror
{
    /**
     * Full list-and-prune reconcile: upload objects the destination is missing
     * and delete destination objects the source no longer has. This scans both
     * the whole source prefix and the whole destination, so it is the expensive
     * path — the manager only runs it once per reconcile window; the fast
     * incremental delta() below handles the routine runs.
     *
     * @param  callable(string):void  $step  progress logger
     * @param  (callable():void)|null  $checkCancel  throws to abort mid-mirror
     * @return array{source:int, uploaded:int, removed:int}
     */
    public function mirror(Filesystem $dest, string $sourcePrefix, string $destPrefix, callable $step, ?callable $checkCancel = null, ?BackupIndex $sourceSet = null, ?BackupIndex $deferred = null): array
    {
        $disk = BlobStore::disk();

        $step('Listing source objects…');
        if ($sourceSet === null) {
            $sourceSet = new BackupIndex;
            foreach ($disk->allFiles($sourcePrefix) as $path) {
                $sourceSet->add($path, $disk->size($path));
            }
        }
        $step('Source has '.count($sourceSet).' object(s).');

        // Existing destination objects (keys relative to the mirror folder).
        $existing = new BackupIndex;
        foreach ($dest->listContents($destPrefix.'/'.$sourcePrefix, true) as $item) {
            if ($item->isFile() && str_starts_with($item->path(), $destPrefix.'/'.$sourcePrefix.'/')) {
                $key = substr($item->path(), strlen($destPrefix) + 1);
                $expectedSize = $sourceSet->size($key);
                if (is_int($expectedSize) && $item instanceof FileAttributes
                    && $item->fileSize() !== null && $item->fileSize() !== $expectedSize) {
                    throw new \RuntimeException('Mirror object size differs from the source.');
                }
                $existing->add($key);
            }
        }

        $uploaded = 0;
        // Objects this run wrote — removed again if the run is cancelled, so a
        // half-finished mirror leaves no orphaned blobs at the destination.
        $written = new BackupIndex;
        try {
            foreach ($sourceSet as $key => $size) {
                if ($existing->size($key) !== null) {
                    continue; // immutable blob already mirrored → skip (no size() HEAD)
                }
                $read = $disk->readStream($key);
                if ($read === null) {
                    throw new \RuntimeException('Could not read a listed mirror object.');
                }
                try {
                    $chunks = BackupArtifact::read($read, $size);
                    ArchiveUpload::send($dest, $destPrefix.'/'.$key, $chunks, $checkCancel ?? static fn () => null);
                } finally {
                    fclose($read);
                }
                $written->add($destPrefix.'/'.$key);
                $uploaded++;
                if ($uploaded % 50 === 0) {
                    $step("Uploaded {$uploaded} new object(s)…");
                    if ($checkCancel) {
                        $checkCancel();
                    }
                }
            }
        } catch (BackupCancelled $e) {
            // Roll back this run's uploads. Don't call $step here — it re-checks
            // the cancel flag and would re-throw before the cleanup completes.
            foreach ($written as $path => $_) {
                $dest->delete($path);
            }
            throw $e;
        }

        // Remove destination objects whose source is gone.
        $removed = 0;
        foreach ($existing as $key => $_) {
            if ($sourceSet->size($key) === null) {
                if ($deferred === null) {
                    $dest->delete($destPrefix.'/'.$key);
                } else {
                    $deferred->add($destPrefix.'/'.$key);
                }
                $removed++;
            }
        }

        $step(sprintf('Mirror complete: %d object(s), %d uploaded, %d stale.', count($sourceSet), $uploaded, $removed));

        return ['source' => count($sourceSet), 'uploaded' => $uploaded, 'removed' => $removed];
    }

    /**
     * Incremental delta upload: given the blob ids added since the last run (from
     * the blob ledger, cheapest possible source of truth), upload just those —
     * no full source scan or destination listing. Check individual keys to avoid
     * overwriting existing copies when replaying the cursor boundary.
     *
     * @param  iterable<string>  $blobIds  ledger blob uuids created since the cursor
     * @param  callable(string):void  $step
     * @param  (callable():void)|null  $checkCancel
     * @return array{uploaded:int, missing:int}
     */
    public function delta(Filesystem $dest, string $sourcePrefix, string $destPrefix, iterable $blobIds, callable $step, ?callable $checkCancel = null): array
    {
        $disk = BlobStore::disk();
        $uploaded = 0;
        $missing = 0;
        $written = new BackupIndex;
        try {
            foreach ($blobIds as $blob) {
                $key = $sourcePrefix.'/'.$blob;
                // Replaying the cursor boundary must never roll back an older copy on cancel.
                if ($dest->fileExists($destPrefix.'/'.$key)) {
                    continue;
                }
                // Ledgered but possibly already gone from disk (freed between runs):
                // readStream throws on a missing object, so treat that as missing —
                // nothing to upload; the periodic reconcile prunes the dest.
                try {
                    $read = $disk->readStream($key);
                } catch (\Throwable $e) {
                    $read = null;
                }
                if ($read === null) {
                    $missing++;

                    continue;
                }
                try {
                    $chunks = BackupArtifact::read($read, $disk->size($key));
                    ArchiveUpload::send($dest, $destPrefix.'/'.$key, $chunks, $checkCancel ?? static fn () => null);
                } finally {
                    fclose($read);
                }
                $written->add($destPrefix.'/'.$key);
                $uploaded++;
                if ($uploaded % 50 === 0) {
                    $step("Uploaded {$uploaded} new object(s)…");
                    if ($checkCancel) {
                        $checkCancel();
                    }
                }
            }
        } catch (BackupCancelled $e) {
            foreach ($written as $path => $_) {
                $dest->delete($path);
            }
            throw $e;
        }

        $step(sprintf('Delta complete: %d uploaded, %d already gone.', $uploaded, $missing));

        return ['uploaded' => $uploaded, 'missing' => $missing];
    }
}
