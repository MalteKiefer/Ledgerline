<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\UploadedFile;

/** Parse only public frame lengths. The client must still authenticate the final tag. */
final class SealedStream
{
    private const FRAME = 4194304 + 17;

    public static function isPaddedSize(int $size): bool
    {
        if ($size < 45) {
            return false;
        }
        $e = (int) floor(log($size, 2));
        $step = 1 << ($e - (int) floor(log($e, 2)) - 1);

        return $size % $step === 0;
    }

    public static function valid(UploadedFile $file, bool $firstPart = false): bool
    {
        $size = $file->getSize();
        if ($size === false || $size < 45) {
            return false;
        }
        $stream = fopen($file->getPathname(), 'rb');
        if (! $stream) {
            return false;
        }
        try {
            $offset = 24;
            while ($offset + 21 <= $size) {
                if (fseek($stream, $offset) !== 0 || strlen($field = (string) fread($stream, 4)) !== 4) {
                    return false;
                }
                $length = unpack('V', $field)[1] ?? null;
                if (! is_int($length)) {
                    return false;
                }
                $offset += 4 + $length;
                if ($length < 17 || $length > self::FRAME || $offset > $size) {
                    return false;
                }
                if ($firstPart && $length === self::FRAME) {
                    // S3 parts may split the next frame at an arbitrary byte.
                    return true;
                }
                $e = (int) floor(log($offset, 2));
                $step = 1 << ($e - (int) floor(log($e, 2)) - 1);
                if ($size === $offset || $size === (int) ceil($offset / $step) * $step) {
                    return true;
                }
                if ($length !== self::FRAME) {
                    return false;
                }
            }

            return false;
        } finally {
            fclose($stream);
        }
    }
}
