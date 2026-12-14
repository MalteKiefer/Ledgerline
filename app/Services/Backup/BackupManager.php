<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Models\BackupJob;
use App\Models\BackupRun;
use App\Services\Backup\Sources\BackupSource;
use App\Services\Backup\Sources\DatabaseSource;
use App\Services\Backup\Sources\DiskArchiveSource;
use App\Services\Backup\Sources\FilesSource;
use App\Services\Backup\Sources\GallerySource;
use App\Services\Backup\Sources\MirrorableSource;
use App\Services\Backup\Sources\ModuleBlobSource;
use App\Support\BlobRegistry;
use App\Support\BlobStore;
use App\Support\Bytes;
use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Str;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use RuntimeException;

/**
 * Runs one backup job end to end: build the source archive, optionally encrypt
 * it, upload it to the destination, prune old versions to the retention limit,
 * record the run and notify. Never throws — every run is recorded as success or
 * failure and reported through the job's notification channel.
 */
final class BackupManager
{
    public function __construct(
        private readonly BackupDestinationFactory $destinations,
        private readonly ArchiveCipher $cipher,
        private readonly BackupNotifier $notifier,
        private readonly DiskMirror $mirror,
    ) {}

    public function run(BackupJob $job): BackupRun
    {
        $run = $job->source === 'all'
            ? $this->runAll($job)
            : $this->runSource($job, $job->source);
        $job->forceFill(['last_run_at' => Carbon::now(), 'last_status' => $run->status])->save();

        return $run;
    }

    /**
     * The "all" alias: back up every registered source in sequence — the database
     * dump followed by each blob source (incrementally, its natural mode). Each
     * source produces its OWN BackupRun so the history shows them individually; a
     * failing source does not stop the rest (runSource never throws). Cancellation
     * mid-sequence stops the whole run.
     */
    private function runAll(BackupJob $job): BackupRun
    {
        $batch = (string) Str::uuid();
        $failure = null;
        $runs = [];
        $snapshot = new BackupSnapshot;
        $deferred = ($job->mode ?? 'mirror') === 'mirror' ? new BackupIndex : null;
        foreach (BackupJob::SOURCES as $source) {
            $last = $this->runSource($job, $source, $batch, $deferred, $snapshot);
            $runs[$source] = $last;
            if ($last->status === 'cancelled') {
                return $last;
            }
            if ($last->status === 'failed') {
                if ($source === 'database') {
                    // Without the database artifact there is no restorable batch.
                    return $last;
                }
                $failure ??= $last;
            }
        }

        if ($failure !== null) {
            return $failure;
        }

        // A partial batch must never advance retention. Each source is
        // read back and checked before it is marked successful.
        try {
            $this->pruneBatch($job, $runs, $deferred);
        } catch (\Throwable) {
            $last->update(['status' => 'failed', 'message' => 'Backup retention failed.']);
            $this->notifier->notify($job, false, 'Backup retention failed.');

            return $last;
        }
        $this->notifier->notify($job, true, 'Verified complete backup batch.');

        return $last;
    }

    /**
     * Keep entire generations. Only remove known older files owned by this
     * job, never a sibling prefix, a mirror or an unrelated destination file.
     *
     * @param  array<string, BackupRun>  $runs
     */
    private function pruneBatch(BackupJob $job, array $runs, ?BackupIndex $deferred): void
    {
        if ($job->destination === null) {
            return;
        }
        $fs = $this->destinations->make($job->destination);
        // Keep the previous mirror usable until even the last source is verified.
        if ($deferred !== null) {
            foreach ($deferred as $path => $_) {
                $fs->delete($path);
            }
        }
        if ($job->retention < 1) {
            return;
        }
        $first = $runs['database'];
        $keep = $job->completeBatchIds($job->retention);
        if (! in_array($first->batch_id, $keep, true)) {
            throw new BackupFailure('Current batch is incomplete.');
        }
        $protected = $job->runs()->whereIn('batch_id', $keep)->pluck('filename')->all();
        foreach ($runs as $current) {
            if ($current->filename === null || str_ends_with($current->filename, '/')) {
                continue;
            }
            foreach ($fs->listContents(dirname($current->filename), false) as $item) {
                if (! $item->isFile() || in_array($item->path(), $protected, true)) {
                    continue;
                }
                if ($job->runs()->where('id', '<', $first->id)->whereNotNull('batch_id')
                    ->where('source', $current->source)->where('filename', $item->path())->exists()) {
                    $fs->delete($item->path());
                }
            }
        }
    }

    /** Run one concrete source end to end (creates + returns its own BackupRun; never throws). */
    private function runSource(BackupJob $job, string $source, ?string $batch = null, ?BackupIndex $deferred = null, ?BackupSnapshot $snapshot = null): BackupRun
    {
        $run = $job->runs()->create(['source' => $source, 'batch_id' => $batch, 'status' => 'running', 'started_at' => Carbon::now()]);
        // Stop at the next checkpoint if the operator requested cancellation
        // (a fresh read, since the flag is set from another process).
        $nextHeartbeat = time() + 60;
        $checkCancel = function () use ($run, &$nextHeartbeat): void {
            if (BackupRun::whereKey($run->id)->value('cancel_requested')) {
                throw new BackupCancelled('Backup cancelled.');
            }
            if (time() >= $nextHeartbeat) {
                $run->touch();
                $nextHeartbeat = time() + 60;
            }
        };

        // Step-by-step log persisted to the run so the operator can see exactly
        // what happened. Flushed after each step so a crash still leaves a trail.
        // Each step is also a cancellation checkpoint.
        $log = [];
        $step = function (string $msg) use (&$log, $run, $checkCancel): void {
            $log[] = Carbon::now()->format('H:i:s').'  '.$msg;
            $run->update(['log' => implode("\n", $log)]);
            $checkCancel();
        };

        // Archive uploaded to the destination this run — removed on cancel so a
        // cancelled run leaves nothing behind. (Mirror uploads clean themselves.)
        $archiveHash = null;
        $uploadedArchive = null;
        $fs = null;
        $verification = [];

        try {
            $snapshotInventory = $source !== 'database' ? $snapshot?->inventory($source) : null;
            $step(sprintf('Backup #%d started (source: %s).', $job->id, $source));
            // Unencrypted backups are allowed (operator opt-out, Security-Register) —
            // for a database source that means the non-ZK rows + wrapped vault keys
            // leave the box in cleartext; the UI warns before saving such a job. What
            // is still impossible: asking to ENCRYPT without a passphrase (any source),
            // which would silently ship a cleartext archive under the illusion of
            // encryption — that is a hard error here (seeder/console/legacy safety net).
            if ($job->encrypt && ! $job->effectivePassphrase()) {
                throw new BackupFailure('Encryption is enabled but no passphrase is set.');
            }
            if ($job->destination === null) {
                throw new BackupFailure('No destination configured for this backup job.');
            }
            $step('Destination #'.$job->destination->id.'.');

            $prefix = (Str::slug($job->name) ?: 'backup').'-'.$job->id;
            if ($batch !== null) {
                // Leave old flat backups untouched, even on the first full reconcile.
                $prefix .= '/sources/'.$source;
            }
            $fs = $this->destinations->make($job->destination);
            // Create the destination folder if the configured path does not exist
            // yet, so a fresh target does not fail the first backup.
            $this->destinations->ensureRoot($fs, $job->destination->driver, $job->destination->config ?? []);

            // Files/Gallery can be either an incremental mirror (default) or a
            // full archive; the database is always a full archive.
            $sourceObj = $this->source($source);
            $useMirror = ($sourceObj instanceof MirrorableSource) && ($job->mode ?? 'mirror') !== 'archive';

            if ($useMirror) {
                /** @var MirrorableSource $sourceObj */
                $diskPrefix = $sourceObj->diskPrefix();
                $ledger = $sourceObj->ledgerModel();
                $filename = $prefix.'/'; // a folder mirror, not a single archive

                // Full list-and-prune reconcile only once per window; every other
                // run is a fast delta of just the blobs added since the cursor.
                $reconcileHoursCfg = config('backup.reconcile_hours', 24);
                $reconcileHours = max(0, is_numeric($reconcileHoursCfg) ? (int) $reconcileHoursCfg : 24);
                // A job-wide cursor cannot describe multiple independent blob ledgers.
                // A changed target or an old job without checkpoints needs a full copy.
                $target = $job->destination->id.':'.$job->destination->updated_at?->getTimestamp().':'.$prefix;
                $checkpoints = $job->mirror_checkpoints ?? [];
                $state = $checkpoints[$source] ?? null;
                if ($state === null || $state['target'] !== $target) {
                    $state = null;
                }
                $since = $state['cursor'] ?? null;
                $needFull = $state === null || $reconcileHours === 0
                    || Carbon::parse($state['full'])->lt(Carbon::now()->subHours($reconcileHours));
                // Bound the cursor before listing. Writes racing this run must be retried.
                $cursor = $snapshotInventory !== null ? $snapshotInventory['cursor'] : $ledger::query()->max('created_at');

                // Capture the exact keys and sizes. An inventory is necessary because
                // unrelated, stale objects can mask omissions in a total-byte check.
                if ($snapshotInventory !== null) {
                    $inventory = $snapshotInventory['files'];
                    $bytes = $snapshotInventory['bytes'];
                } else {
                    $inventory = new BackupIndex;
                    $bytes = 0;
                    foreach ($ledger::query()->select('blob', 'size')->toBase()->lazyById(1000, 'blob') as $offset => $row) {
                        if ($offset % 1000 === 0) {
                            $checkCancel();
                        }
                        if (! is_string($row->blob)) {
                            throw new BackupFailure('Invalid blob ledger entry.');
                        }
                        $path = $diskPrefix.'/'.$row->blob;
                        $size = is_numeric($row->size) ? (int) $row->size : BlobStore::disk()->size($path);
                        $inventory->add($path, $size);
                        $bytes += $size;
                    }
                }
                $hash = hash_init('sha256');
                foreach ($inventory->inventory() as $line) {
                    hash_update($hash, $line);
                }
                $archiveHash = hash_final($hash);
                $changed = $archiveHash !== ($state['inventory'] ?? null);

                if ($needFull) {
                    $step('Full reconcile of '.$source.'…');
                    $r = $this->mirror->mirror($fs, $diskPrefix, $prefix, $step, $checkCancel, $this->checkedFiles($sourceObj, $snapshotInventory['files'] ?? null), $deferred);
                    $full = Carbon::now()->toIso8601String();
                    $summary = sprintf('%s (%s, %d uploaded, %d stale, full reconcile)', $source, Bytes::format($bytes), $r['uploaded'], $r['removed']);
                } else {
                    $step('Incremental mirror of '.$source.'…');
                    // Gallery and contacts round to the hour. Recheck that whole
                    // boundary when membership changes, but skip remote HEAD calls
                    // entirely for a byte-for-byte identical inventory.
                    $newBlobs = [];
                    if ($changed && $snapshotInventory !== null) {
                        $newBlobs = $since === null
                            ? $snapshotInventory['files']->paths($diskPrefix.'/')
                            : $snapshotInventory['delta']->paths();
                    } elseif ($changed) {
                        $newBlobs = $ledger::query()->select('blob')
                            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
                            ->toBase()->lazyById(1000, 'blob')
                            ->map(static fn (object $row): string => is_string($row->blob) ? $row->blob : '');
                    }
                    $r = $this->mirror->delta($fs, $diskPrefix, $prefix, $newBlobs, $step, $checkCancel);
                    if ($r['missing'] > 0) {
                        throw new BackupFailure('Mirror incomplete: could not read '.$r['missing'].' ledger object(s).');
                    }
                    $full = $state['full'];
                    $summary = sprintf('%s (%s, %d new)', $source, Bytes::format($bytes), $r['uploaded']);
                }
                if ($changed || $needFull) {
                    $manifest = $filename.'inventory-'.$archiveHash.'.jsonl';
                    ArchiveUpload::send($fs, $manifest, $inventory->inventory(), $checkCancel);
                    foreach ($fs->listContents($prefix, false) as $entry) {
                        if ($entry->isFile() && $entry->path() !== $manifest
                            && preg_match('/^inventory-[a-f0-9]{64}\.jsonl$/D', basename($entry->path()))) {
                            if ($deferred !== null) {
                                $deferred->add($entry->path());
                            } else {
                                $fs->delete($entry->path());
                            }
                        }
                    }
                }
                $checkpoints[$source] = ['inventory' => $archiveHash, 'target' => $target, 'full' => $full, 'cursor' => is_string($cursor) ? $cursor : null];
                if ($batch !== null) {
                    $verified = app(BackupVerifier::class)->verifyMirror($fs, $filename, $archiveHash, $checkCancel);
                    $step($verified['message']);
                    $verification = $this->verificationMetadata($verified['message']);
                }
                $job->forceFill(['mirror_checkpoints' => $checkpoints])->save();
            } else {
                $step('Building '.$source.' archive…');
                $base = $prefix.'/'.Carbon::now()->format('Y-m-d_His').'-'.sprintf('%020d', $run->id);
                $upload = function (BackupArtifact $artifact) use ($job, $fs, $base, $step, $checkCancel, &$uploadedArchive): array {
                    $chunks = $artifact->chunks();
                    $filename = $base.'.'.$artifact->extension;
                    if ($job->encrypt) {
                        $passphrase = $job->effectivePassphrase();
                        if ($passphrase === null) {
                            throw new BackupFailure('Encryption is enabled but no passphrase is set.');
                        }
                        $chunks = $this->cipher->encrypt($chunks, $passphrase);
                        $filename .= '.enc';
                    }

                    $step('Streaming archive to destination…');
                    [$bytes, $hash] = ArchiveUpload::send($fs, $filename, $chunks, $checkCancel);
                    $uploadedArchive = $filename;

                    return [$filename, $bytes, $hash];
                };
                if ($sourceObj instanceof DatabaseSource && $snapshot !== null) {
                    [$filename, $bytes, $archiveHash] = $sourceObj->withSnapshot(
                        function (ConnectionInterface $connection, BackupArtifact $dump) use ($snapshot, $job, $checkCancel, $upload): array {
                            $snapshot->capture($connection, $job, $checkCancel);

                            return $upload($dump);
                        }
                    );
                } else {
                    $artifact = $sourceObj instanceof DiskArchiveSource && $sourceObj instanceof MirrorableSource
                        ? $sourceObj->build($this->checkedFiles($sourceObj, $snapshotInventory['files'] ?? null))
                        : $sourceObj->build();
                    [$filename, $bytes, $archiveHash] = $upload($artifact);
                }
                $step('Verifying the uploaded archive before retention…');
                try {
                    $verified = app(BackupVerifier::class)->verifyArchive($fs, $filename, $archiveHash, $job->effectivePassphrase(), $checkCancel);
                } catch (BackupCancelled $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    try {
                        $fs->delete($filename);
                    } catch (\Throwable) {
                        // Preserve the original failure.
                    }
                    $run->update(['verified_at' => Carbon::now(), 'verify_status' => 'failed']);
                    throw $e;
                }
                $step($verified['message']);
                $verification = $this->verificationMetadata($verified['message']);

                if ($batch === null) {
                    $deleted = $this->prune($fs, $prefix, $job->retention, $filename);
                    $log[] = Carbon::now()->format('H:i:s').'  Retention: removed '.$deleted.' old version(s).';
                }

                $summary = sprintf('%s (%s)', $source, Bytes::format($bytes));
            }

            // Log the completion directly (not via $step) so a cancel requested
            // at the very end can't flip an already-finished run to cancelled.
            $log[] = Carbon::now()->format('H:i:s').'  Done: '.$summary;
            $run->update([
                'status' => 'success',
                'finished_at' => Carbon::now(),
                'bytes' => $bytes,
                'filename' => $filename,
                'archive_sha256' => $archiveHash,
                'log' => implode("\n", $log),
            ] + $verification);
            if ($batch === null) {
                $this->notifier->notify($job, true, $summary);
            }
        } catch (BackupCancelled $e) {
            // Remove any complete archive already pushed this run. (Mirror runs
            // roll back their own partial uploads inside DiskMirror.)
            if ($uploadedArchive !== null && $fs !== null) {
                try {
                    $fs->delete($uploadedArchive);
                    $log[] = Carbon::now()->format('H:i:s').'  Removed uploaded archive.';
                } catch (\Throwable) { /* best effort */
                }
            }
            $log[] = Carbon::now()->format('H:i:s').'  Cancelled by request.';
            $run->update(['status' => 'cancelled', 'finished_at' => Carbon::now(), 'message' => 'Cancelled.', 'log' => implode("\n", $log)]);
        } catch (\Throwable $e) {
            // Driver exceptions may include credentials, full URLs or file contents.
            $detail = $e instanceof BackupFailure ? $e->getMessage() : 'Backup failed ('.class_basename($e).').';
            $log[] = Carbon::now()->format('H:i:s').'  FAILED: '.$detail;
            $run->update(['status' => 'failed', 'finished_at' => Carbon::now(), 'message' => Str::limit($detail, 1000), 'log' => implode("\n", $log)]);
            $this->notifier->notify($job, false, Str::limit($detail, 300));
        }

        return $run->refresh();
    }

    /** @return array{verified_at: Carbon, verify_status: string, verify_message: string} */
    private function verificationMetadata(string $message): array
    {
        return ['verified_at' => Carbon::now(), 'verify_status' => 'ok', 'verify_message' => $message];
    }

    /**
     * Refuse to prune a working backup if the source disk is empty or incomplete.
     * Pass this same listing to the writer so a second scan cannot hide a missing blob.
     */
    private function checkedFiles(MirrorableSource $source, ?BackupIndex $expected = null): BackupIndex
    {
        $prefix = $source->diskPrefix();
        $disk = BlobStore::disk();
        $files = new BackupIndex;
        if ($disk instanceof FilesystemAdapter) {
            // Reuse object sizes from the listing instead of a HEAD per remote blob.
            foreach ($disk->getDriver()->listContents($prefix, true) as $item) {
                if ($item instanceof FileAttributes) {
                    $files->add($item->path(), $item->fileSize() ?? $disk->size($item->path()));
                }
            }
        } else {
            foreach ($disk->allFiles($prefix) as $file) {
                $files->add($file, $disk->size($file));
            }
        }
        if ($expected !== null) {
            foreach ($expected as $path => $size) {
                $this->checkFile($prefix, $files->size($path), $size);
            }

            return $expected;
        }

        $ledger = $source->ledgerModel();
        // Page by the unique blob key. PDO may buffer an entire cursor, and
        // integrity checks only need two scalar fields, not hydrated models.
        foreach ($ledger::query()->select('blob', 'size')->toBase()->lazyById(1000, 'blob') as $row) {
            $this->checkFile(
                $prefix,
                is_string($row->blob) ? $files->size($prefix.'/'.$row->blob) : null,
                is_numeric($row->size) ? (int) $row->size : null
            );
        }

        return $files;
    }

    private function checkFile(string $prefix, ?int $actual, ?int $expected): void
    {
        if ($actual === null) {
            throw new BackupFailure('Incomplete '.$prefix.' source: a registered blob is missing.');
        }
        if ($expected !== null && $actual !== $expected) {
            throw new BackupFailure('Incomplete '.$prefix.' source: a registered blob has the wrong size.');
        }
    }

    private function source(string $source): BackupSource
    {
        return match ($source) {
            'database' => app(DatabaseSource::class),
            'files' => app(FilesSource::class),
            'gallery' => app(GallerySource::class),
            // Every other registered blob prefix (notes/passwords/invoices/
            // contacts/explore/shared-folders) mirrors/archives through the
            // generalised source; an unknown key still throws below.
            default => in_array($source, BlobRegistry::modules(), true)
                ? new ModuleBlobSource($source)
                : throw new RuntimeException("Unknown backup source: {$source}"),
        };
    }

    /** Keep only the newest $retention objects under the job's prefix; returns how many were deleted. */
    private function prune(Filesystem $fs, string $prefix, int $retention, string $current): int
    {
        if ($retention < 1) {
            return 0;
        }
        $files = [];
        foreach ($fs->listContents($prefix, false) as $item) {
            if ($item->isFile() && $item->path() !== $current && preg_match('/\.(?:sql|sqlite|tar)\.gz(?:\.enc)?$/D', $item->path())) {
                // Prefer the object's mtime, but SFTP/WebDAV (and some S3 listings)
                // return null → (int) null === 0 for every item, which would make usort
                // arbitrary and could prune the just-uploaded newest archive. Fall back
                // to the timestamp encoded in the filename (Y-m-d_His) so ordering stays
                // correct even when the adapter omits mtimes.
                $mtime = $item->lastModified();
                $ts = is_int($mtime) && $mtime > 0 ? $mtime : 0;
                if ($ts === 0 && preg_match('/^\d{4}-\d{2}-\d{2}_\d{6}/', basename($item->path()), $m) === 1) {
                    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d_His', $m[0]);
                    if ($parsed !== false && $parsed->format('Y-m-d_His') === $m[0]) {
                        $ts = $parsed->getTimestamp();
                    }
                }
                if ($ts > 0) {
                    $files[] = ['path' => $item->path(), 'ts' => $ts];
                }
            }
        }
        usort($files, fn (array $a, array $b): int => [$b['ts'], $b['path']] <=> [$a['ts'], $a['path']]);
        $old = array_slice($files, $retention - 1);
        foreach ($old as $f) {
            $fs->delete($f['path']);
        }

        return count($old);
    }
}
