<?php

declare(strict_types=1);

namespace App\Services\Backup;

use Aws\S3\S3ClientInterface;
use GuzzleHttp\Psr7\Utils;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Filesystem;
use League\Flysystem\PathPrefixer;
use League\Flysystem\WhitespacePathNormalizer;
use Throwable;

/**
 * S3/B2. Explicit sequential parts bound RAM and allow aborting the remote
 * upload if the dump, encryption or cancellation check fails mid-stream.
 */
final class BucketFilesystem extends Filesystem
{
    public function __construct(
        private readonly S3ClientInterface $client,
        private readonly string $bucket,
        private readonly string $root,
    ) {
        parent::__construct(new AwsS3V3Adapter($client, $bucket, $root, streamReads: true));
    }

    /** @param  iterable<string>  $chunks */
    public function upload(string $path, iterable $chunks): void
    {
        $key = (new PathPrefixer($this->root))->prefixPath((new WhitespacePathNormalizer)->normalizePath($path));
        $target = ['Bucket' => $this->bucket, 'Key' => $key];
        $limit = config('backup.part_mib', 32);
        $partBytes = max(5, min(256, is_numeric($limit) ? (int) $limit : 32)) * 1048576;
        $buffer = fopen('php://memory', 'w+b');
        if ($buffer === false) {
            throw new BackupFailure('Could not allocate upload buffer.');
        }
        $parts = [];
        $used = 0;
        try {
            foreach ($chunks as $chunk) {
                for ($offset = 0; $offset < strlen($chunk); $offset += $take) {
                    if ($used === $partBytes) {
                        if (! isset($target['UploadId'])) {
                            $id = $this->client->createMultipartUpload($target)['UploadId'];
                            if (! is_string($id) || $id === '') {
                                throw new BackupFailure('Missing multipart upload ID.');
                            }
                            $target['UploadId'] = $id;
                        }
                        $parts[] = $this->part($target, $buffer, count($parts) + 1);
                        if (! ftruncate($buffer, 0) || ! rewind($buffer)) {
                            throw new BackupFailure('Could not reset upload buffer.');
                        }
                        $used = 0;
                    }
                    $take = min(strlen($chunk) - $offset, $partBytes - $used);
                    if (fwrite($buffer, substr($chunk, $offset, $take)) !== $take) {
                        throw new BackupFailure('Could not buffer upload part.');
                    }
                    $used += $take;
                }
            }
            if (! isset($target['UploadId'])) {
                rewind($buffer);
                $this->client->putObject($target + ['Body' => $buffer]);

                return;
            }
            $parts[] = $this->part($target, $buffer, count($parts) + 1);
            $this->client->completeMultipartUpload($target + ['MultipartUpload' => ['Parts' => $parts]]);
        } catch (Throwable $e) {
            if (isset($target['UploadId'])) {
                try {
                    $this->client->abortMultipartUpload($target);
                } catch (Throwable) {
                    // A bucket lifecycle rule should also expire abandoned uploads.
                }
            }
            throw $e;
        } finally {
            if (is_resource($buffer)) {
                fclose($buffer);
            }
        }
    }

    /**
     * @param  array{Bucket:string, Key:string, UploadId:string}  $target
     * @param  resource  $buffer
     * @return array{PartNumber:int, ETag:string}
     */
    private function part(array $target, $buffer, int $number): array
    {
        if ($number > 10000) {
            throw new BackupFailure('Too many parts. Increase BACKUP_PART_MIB.');
        }
        rewind($buffer);
        $body = Utils::streamFor($buffer);
        try {
            $etag = $this->client->uploadPart($target + ['PartNumber' => $number, 'Body' => $body])['ETag'];
        } finally {
            $body->detach();
        }
        if (! is_string($etag) || $etag === '') {
            throw new BackupFailure('Missing multipart ETag.');
        }

        return ['PartNumber' => $number, 'ETag' => $etag];
    }
}
