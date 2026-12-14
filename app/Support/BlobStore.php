<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Single entry point for the ciphertext disk that backs files, photos,
 * contact avatars and exports. Every module used to inline the files disk;
 * routing them through here makes the backing disk (local / S3 / R2) a
 * one-line change.
 */
final class BlobStore
{
    public static function hasPrivateBucket(): bool
    {
        $key = 'filesystems.disks.'.config()->string('files.disk');

        return config("$key.driver") === 's3'
            && filled(config("$key.bucket"))
            && blank(config("$key.url"))
            && blank(config("$key.root"))
            && config("$key.visibility", 'private') === 'private'
            && config("$key.stream_reads") === true
            && config("$key.throw") === true;
    }

    public static function disk(): Filesystem
    {
        if (laravel_cloud() && ! self::hasPrivateBucket()) {
            throw new \RuntimeException('A dedicated private S3 disk is required on Laravel Cloud.');
        }
        $disk = config('files.disk');

        return Storage::disk(is_string($disk) ? $disk : null);
    }

    /**
     * Apply the standard immutable-blob headers to a response that streams
     * raw ciphertext. Called after the disk response is created.
     *
     * Headers (byte-exact):
     *   Content-Type:             application/octet-stream
     *   X-Content-Type-Options:   nosniff
     *   Content-Security-Policy:  default-src 'none'; sandbox
     *   Cache-Control:            private, max-age=31536000, immutable
     *   ETag:                     "$etag"
     */
    public static function immutableResponse(
        StreamedResponse $r,
        string $etag,
    ): StreamedResponse {
        $r->headers->set('Content-Type', 'application/octet-stream');
        $r->headers->set('X-Content-Type-Options', 'nosniff');
        $r->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $r->headers->set('Cache-Control', 'private, max-age=31536000, immutable');
        $r->headers->set('ETag', '"'.$etag.'"');

        return $r;
    }
}
