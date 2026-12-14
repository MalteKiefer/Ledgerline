<?php

declare(strict_types=1);

namespace App\Support\Mail;

use App\Rules\SealedPayload;

/** Structural checks only. The recipient authenticates the ciphertext on open. */
final class SealedMail
{
    public static function validKey(string $json): bool
    {
        return SealedPayload::MemberKey->accepts($json);
    }

    /** Vault.sealMailBlob emits a 24 byte header, little endian length and one authenticated frame. */
    public static function validFrame(string $header, int $size): bool
    {
        return $size > 45 && strlen($header) >= 28 && substr($header, 24, 4) === pack('V', $size - 28);
    }
}
