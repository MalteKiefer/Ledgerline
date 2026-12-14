<?php

declare(strict_types=1);

namespace App\Support;

final class KeyMaterial
{
    /** Strict standard base64, including canonical padding and an exact byte count. */
    public static function decode(mixed $value, int $bytes): ?string
    {
        if (! is_string($value) || strlen($value) !== 4 * (int) ceil($bytes / 3)) {
            return null;
        }
        $decoded = base64_decode($value, true);

        return $decoded !== false && strlen($decoded) === $bytes && base64_encode($decoded) === $value ? $decoded : null;
    }

    public static function wrapped(string $json, int $bytes): bool
    {
        $box = json_decode($json, true, 3);

        return is_array($box) && count($box) === 2
            && json_encode($box, JSON_UNESCAPED_SLASHES) === $json
            && self::decode($box['n'] ?? null, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) !== null
            && self::decode($box['c'] ?? null, $bytes + SODIUM_CRYPTO_SECRETBOX_MACBYTES) !== null;
    }
}
