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
use App\Support\Redactor;
use Carbon\Carbon;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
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
        foreach (BackupJob::SOURCES as $source) {
            $last = $this->runSource($job, $source, $batch);
            if ($last->status === 'cancelled') {
                return $last;
            }
            if ($last->status === 'failed') {
                $failure ??= $last;
            }
        }

        return $failure ?? $last;
    }

    /** Run one concrete source end to end (creates + returns its own BackupRun; never throws). */
    private function runSource(BackupJob $job, string $source, ?string $batch = null): BackupRun
    {
        $run = $job->runs()->create(['source' => $source, 'batch_id' => $batch, 'status' => 'running', 'started_at' => Carbon::now()]);
        $workDir = storage_path('app/backup-tmp/'.Str::uuid()->toString());
        File::ensureDirectoryExists($workDir, 0700);
        // Fail loud + actionable instead of a cryptic repeated mkdir warning when
        // the storage/app volume is owned by the wrong uid (e.g. after a base-image
        // change): the fix is to chown storage/app to the container's app user.
        if (! is_dir($workDir) || ! is_writable($workDir)) {
            throw new RuntimeException('Backup work directory is not writable: '.$workDir.'. Check ownership of storage/app (chown it to the app container user).');
        }

        // Stop at the next checkpoint if the operator requested cancellation
        // (a fresh read, since the flag is set from another process).
        $checkCancel = function () use ($run): void {
            if (BackupRun::whereKey($run->id)->value('cancel_requested')) {
                throw new BackupCancelled('Backup cancelled.');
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

        try {
            $step(sprintf('Backup "%s" started (source: %s).', $job->name, $source));
            // Unencrypted backups are allowed (operator opt-out, Security-Register) —
            // for a database source that means the non-ZK rows + wrapped vault keys
            // leave the box in cleartext; the UI warns before saving such a job. What
            // is still impossible: asking to ENCRYPT without a passphrase (any source),
            // which would silently ship a cleartext archive under the illusion of
            // encryption — that is a hard error here (seeder/console/legacy safety net).
            if ($job->encrypt && ! $job->effectivePassphrase()) {
                throw new RuntimeException('Encryption is enabled but no passphrase is set.');
            }
            if ($job->destination === null) {
                throw new RuntimeException('No destination configured for this backup job.');
            }
            $step('Destination: '.$job->destination->name.' ('.$job->destination->driver.').');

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
                // Total stored size comes straight from the blob ledger (one SQL
                // sum) instead of a size() HEAD per object — the metric no longer
                // costs tens of thousands of storage calls per run.
                $bytes = (int) $ledger::query()->sum('size');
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
                $cursor = $ledger::query()->max('created_at');

                if ($needFull) {
                    $step('Full reconcile of '.$source.' → '.$prefix.'…');
                    $r = $this->mirror->mirror($fs, $diskPrefix, $prefix, $step, $checkCancel, $this->checkedFiles($sourceObj));
                    $full = Carbon::now()->toIso8601String();
                    $summary = sprintf('%s → %s (%s, %d uploaded, %d removed, full reconcile)', $source, $prefix, Bytes::format($bytes), $r['uploaded'], $r['removed']);
                } else {
                    $step('Incremental mirror of '.$source.' → '.$prefix.'…');
                    // Use >= not >: gallery/file blobs stamp created_at to the START OF
                    // THE HOUR, so many blobs share one timestamp. A strict > cursor
                    // (= max(created_at)) would skip every blob added later in the same
                    // hour as the previous run — silently omitting them from the mirror.
                    // delta() is idempotent (it skips objects already at the destination),
                    // so re-considering the boundary hour only re-uploads what's genuinely
                    // missing.
                    $newBlobs = $ledger::query()
                        ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
                        ->orderBy('created_at')
                        ->pluck('blob')
                        ->map(static fn (mixed $b): string => is_scalar($b) ? (string) $b : '')
                        ->all();
                    $r = $this->mirror->delta($fs, $diskPrefix, $prefix, $newBlobs, $step, $checkCancel);
                    if ($r['missing'] > 0) {
                        throw new RuntimeException('Mirror incomplete: could not read '.$r['missing'].' ledger object(s).');
                    }
                    $full = $state['full'];
                    $summary = sprintf('%s → %s (%s, %d new)', $source, $prefix, Bytes::format($bytes), $r['uploaded']);
                }
                $checkpoints[$source] = ['target' => $target, 'full' => $full, 'cursor' => is_string($cursor) ? $cursor : null];
                $job->forceFill(['mirror_checkpoints' => $checkpoints])->save();
            } else {
                $step('Building '.$source.' archive…');
                $artifact = $sourceObj instanceof DiskArchiveSource && $sourceObj instanceof MirrorableSource
                    ? $sourceObj->build($workDir, $this->checkedFiles($sourceObj))
                    : $sourceObj->build($workDir);
                $uploadPath = $artifact->path;
                $extension = $artifact->extension;
                $step('Archive built: '.Bytes::format((int) (filesize($uploadPath) ?: 0)).'.');

                if ($job->encrypt) {
                    $passphrase = $job->effectivePassphrase();
                    if ($passphrase === null) {
                        throw new RuntimeException('Encryption is enabled but no passphrase is set.');
                    }
                    $step('Encrypting archive…');
                    $encPath = $artifact->path.'.enc';
                    $this->cipher->encryptFile($artifact->path, $encPath, $passphrase);
                    @unlink($artifact->path);
                    $uploadPath = $encPath;
                    $extension .= '.enc';
                    $step('Encrypted: '.Bytes::format((int) (filesize($uploadPath) ?: 0)).'.');
                }

                $filename = $prefix.'/'.Carbon::now()->format('Y-m-d_His').'-'.sprintf('%020d', $run->id).'.'.$extension;
                $step('Uploading to '.$filename.'…');
                $archiveHash = hash_file('sha256', $uploadPath);
                if ($archiveHash === false) {
                    throw new RuntimeException('Could not hash the staged archive.');
                }
                $stream = fopen($uploadPath, 'rb');
                if ($stream === false) {
                    throw new RuntimeException('Could not open the staged archive for upload.');
                }
                try {
                    $fs->writeStream($filename, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $uploadedArchive = $filename;
                $step('Upload complete.');

                $bytes = (int) (filesize($uploadPath) ?: 0);
                $deleted = $this->prune($fs, $prefix, $job->retention, $filename);
                // Once retention has run, cancellation must not remove the remaining copy.
                $log[] = Carbon::now()->format('H:i:s').'  '.($deleted > 0
                    ? sprintf('Retention: kept %d, removed %d old version(s).', $job->retention, $deleted)
                    : sprintf('Retention: keeping up to %d version(s).', $job->retention));

                $summary = sprintf('%s → %s (%s)', $source, $filename, Bytes::format($bytes));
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
            ]);
            $this->notifier->notify($job, true, $summary);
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
            $detail = $this->describe($e);
            $log[] = Carbon::now()->format('H:i:s').'  FAILED: '.$detail;
            $run->update(['status' => 'failed', 'finished_at' => Carbon::now(), 'message' => Str::limit($detail, 1000), 'log' => implode("\n", $log)]);
            $this->notifier->notify($job, false, Str::limit($detail, 300));
        } finally {
            File::deleteDirectory($workDir);
        }

        return $run->refresh();
    }

    /** Full exception chain as a readable one-liner (root cause included). */
    private function describe(\Throwable $e): string
    {
        $parts = [];
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            $parts[] = class_basename($cur).': '.$this->redact($cur->getMessage());
        }

        return implode(' ← ', array_unique($parts));
    }

    /**
     * Strip credentials a dumper/driver may have echoed into its error (e.g. a
     * mysqldump command line or a connection URI), since this detail is stored
     * on the run and shown in the UI.
     */
    private function redact(string $message): string
    {
        return Redactor::redact($message);
    }

    /**
     * Refuse to prune a working backup if the source disk is empty or incomplete.
     * Pass this same listing to the writer so a second scan cannot hide a missing blob.
     *
     * @return array<string, int>
     */
    private function checkedFiles(MirrorableSource $source): array
    {
        $prefix = $source->diskPrefix();
        $disk = BlobStore::disk();
        $files = [];
        if ($disk instanceof FilesystemAdapter) {
            // Reuse object sizes from the listing instead of a HEAD per remote blob.
            foreach ($disk->getDriver()->listContents($prefix, true) as $item) {
                if ($item instanceof FileAttributes) {
                    $files[$item->path()] = $item->fileSize() ?? $disk->size($item->path());
                }
            }
        } else {
            foreach ($disk->allFiles($prefix) as $file) {
                $files[$file] = $disk->size($file);
            }
        }
        $ledger = $source->ledgerModel();
        foreach ($ledger::query()->select('blob', 'size')->cursor() as $row) {
            $blob = $row->getAttribute('blob');
            if (! is_string($blob) || ! isset($files[$prefix.'/'.$blob])) {
                throw new RuntimeException('Incomplete '.$prefix.' source: a registered blob is missing.');
            }
            $size = $row->getAttribute('size');
            if (is_numeric($size) && $files[$prefix.'/'.$blob] !== (int) $size) {
                throw new RuntimeException('Incomplete '.$prefix.' source: a registered blob has the wrong size.');
            }
        }

        return $files;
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
        $anyMtime = false;
        foreach ($fs->listContents($prefix, false) as $item) {
            if ($item->isFile() && $item->path() !== $current) {
                // Prefer the object's mtime, but SFTP/WebDAV (and some S3 listings)
                // return null → (int) null === 0 for every item, which would make usort
                // arbitrary and could prune the just-uploaded newest archive. Fall back
                // to the timestamp encoded in the filename (Y-m-d_His) so ordering stays
                // correct even when the adapter omits mtimes.
                $mtime = $item->lastModified();
                $ts = is_int($mtime) && $mtime > 0 ? $mtime : 0;
                if ($ts > 0) {
                    $anyMtime = true;
                } elseif (preg_match('/(\d{4})-(\d{2})-(\d{2})_(\d{2})(\d{2})(\d{2})/', basename($item->path()), $m) === 1) {
                    $ts = (int) sprintf('%s%s%s%s%s%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6]);
                    $anyMtime = true;
                }
                $files[] = ['path' => $item->path(), 'ts' => $ts];
            }
        }
        // If NO object yielded a usable timestamp (neither mtime nor a parseable name),
        // refuse to prune rather than delete an arbitrary — possibly the newest — archive.
        if (! $anyMtime && count($files) >= $retention) {
            return 0;
        }
        usort($files, fn (array $a, array $b): int => [$b['ts'], $b['path']] <=> [$a['ts'], $a['path']]);
        $old = array_slice($files, $retention - 1);
        foreach ($old as $f) {
            $fs->delete($f['path']);
        }

        return count($old);
    }
}
