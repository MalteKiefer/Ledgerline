<?php

declare(strict_types=1);

namespace App\Support\Mail;

/** Structural checks only. The recipient authenticates the ciphertext on open. */
final class SealedMail
{
    public static function validKey(string $json): bool
    {
        $key = json_decode($json, true, 4);
        if (! is_array($key) || count($key) !== 5 || ($key['suite'] ?? null) !== 1) {
            return false;
        }
        foreach (['epk' => 32, 'kem_ct' => 1088, 'c' => 48, 'n' => 24] as $field => $length) {
            $value = $key[$field] ?? null;
            $bytes = is_string($value) ? base64_decode($value, true) : false;
            if ($bytes === false || strlen($bytes) !== $length || base64_encode($bytes) !== $value) {
                return false;
            }
        }

        return true;
    }

    /** Vault.sealMailBlob emits a 24 byte header, little endian length and one authenticated frame. */
    public static function validFrame(string $header, int $size): bool
    {
        return $size > 45 && strlen($header) >= 28 && substr($header, 24, 4) === pack('V', $size - 28);
    }
}
