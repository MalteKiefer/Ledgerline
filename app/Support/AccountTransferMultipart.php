<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AccountTransferObject;
use Aws\S3\Exception\S3Exception;
use Illuminate\Filesystem\AwsS3V3Adapter;

final class AccountTransferMultipart
{
    public const PART_BYTES = 8 * 1024 * 1024;

    public static function supported(): bool
    {
        return BlobStore::disk() instanceof AwsS3V3Adapter;
    }

    public static function begin(AccountTransferObject $object): string
    {
        [$disk, $location] = self::location($object);
        $id = $disk->getClient()->createMultipartUpload($location)['UploadId'] ?? null;
        abort_unless(is_string($id) && $id !== '' && strlen($id) <= 1024, 502);

        return $id;
    }

    /** @param resource $body */
    public static function part(AccountTransferObject $object, int $number, $body): string
    {
        [$disk, $location] = self::location($object);
        $etag = $disk->getClient()->uploadPart($location + [
            'UploadId' => self::uploadId($object),
            'PartNumber' => $number,
            'Body' => $body,
        ])['ETag'] ?? null;
        abort_unless(is_string($etag) && $etag !== '' && strlen($etag) <= 256, 502);

        return $etag;
    }

    /** @param list<array{PartNumber: int, ETag: string}> $parts */
    public static function complete(AccountTransferObject $object, array $parts): void
    {
        [$disk, $location] = self::location($object);
        try {
            $disk->getClient()->completeMultipartUpload($location + [
                'UploadId' => self::uploadId($object),
                'MultipartUpload' => ['Parts' => $parts],
            ]);
        } catch (S3Exception $e) {
            $code = $e->getAwsErrorCode();
            abort_if(in_array($code, ['InvalidPart', 'InvalidPartOrder', 'EntityTooSmall'], true), 422);
            // A retry can follow a committed storage write whose response was lost.
            if ($code !== 'NoSuchUpload') {
                throw $e;
            }
        }
        $length = $disk->getClient()->headObject($location)['ContentLength'] ?? null;
        abort_unless(is_numeric($length) && (int) $length === $object->size, 502);
    }

    public static function abort(AccountTransferObject $object): void
    {
        if ($object->multipart_upload_id === null || $object->ready) {
            return;
        }
        [$disk, $location] = self::location($object);
        try {
            $disk->getClient()->abortMultipartUpload($location + ['UploadId' => $object->multipart_upload_id]);
        } catch (S3Exception $e) {
            if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                throw $e;
            }
        }
    }

    private static function uploadId(AccountTransferObject $object): string
    {
        $id = $object->multipart_upload_id;
        abort_unless(is_string($id) && $id !== '', 409);

        return $id;
    }

    /** @return array{AwsS3V3Adapter, array{Bucket: string, Key: string}} */
    private static function location(AccountTransferObject $object): array
    {
        $disk = BlobStore::disk();
        abort_unless($disk instanceof AwsS3V3Adapter, 409);

        return [$disk, [
            'Bucket' => config()->string('filesystems.disks.'.config()->string('files.disk').'.bucket'),
            'Key' => $disk->path(BlobRegistry::prefix($object->module).'/'.$object->blob),
        ]];
    }
}
