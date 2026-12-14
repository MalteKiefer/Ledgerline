<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\BlobRegistry;
use App\Support\BlobStore;
use Aws\S3\Exception\S3Exception;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Str;
use Throwable;

final class SweepMultipartUploads extends Command
{
    /** An upload session expires after twelve hours. Allow an extra twelve hours. */
    private const ABANDONED_HOURS = 24;

    /** Bound cleanup work for this scheduler pass. */
    private const MAX_ABORTS = 512;

    protected $signature = 'blobs:sweep-multipart';

    protected $description = 'Abort abandoned S3 multipart sessions in the blob namespace';

    public function handle(): int
    {
        $disk = BlobStore::disk();
        if (! $disk instanceof AwsS3V3Adapter) {
            return self::SUCCESS;
        }
        $name = config()->string('files.disk');
        $bucket = config()->string("filesystems.disks.$name.bucket");
        $client = $disk->getClient();
        $cutoff = CarbonImmutable::now()->subHours(self::ABANDONED_HOURS);
        $attempted = $aborted = $failed = 0;
        foreach (BlobRegistry::modules() as $module) {
            // Derive the exact prefix via the same adapter as chunk initialization.
            $prefix = $disk->path(BlobRegistry::prefix($module)).'/';
            try {
                $uploads = $client->getPaginator('ListMultipartUploads', [
                    'Bucket' => $bucket, 'Prefix' => $prefix, 'MaxUploads' => 500,
                ])->search('Uploads[]');
                foreach ($uploads as $upload) {
                    if ($attempted >= self::MAX_ABORTS) {
                        break 2;
                    }
                    $key = is_array($upload) ? ($upload['Key'] ?? null) : null;
                    $id = is_array($upload) ? ($upload['UploadId'] ?? null) : null;
                    $started = is_array($upload) ? ($upload['Initiated'] ?? null) : null;
                    if (! is_string($key) || ! str_starts_with($key, $prefix)
                        || ! Str::isUuid(substr($key, strlen($prefix)))
                        || ! is_string($id) || $id === ''
                        || ! $started instanceof DateTimeInterface || $started > $cutoff) {
                        continue;
                    }
                    $attempted++;
                    try {
                        $client->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $id]);
                        $aborted++;
                    } catch (S3Exception $e) {
                        if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                            $failed++;
                        }
                    }
                }
            } catch (Throwable) {
                $failed++;
            }
        }

        $this->info("Aborted {$aborted} expired multipart upload(s).");
        if ($failed > 0) {
            $this->error('Multipart cleanup could not reach storage or lacks list/abort access. Check the bucket lifecycle rule.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
