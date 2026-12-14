<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\KeyMaterial;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Reject malformed envelopes before persistence. Only clients can authenticate their contents. */
enum SealedPayload implements ValidationRule
{
    case Root;
    case PublicShare;
    case MemberKey;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! $this->accepts($value)) {
            $fail('Invalid sealed envelope.');
        }
    }

    public function accepts(string $json): bool
    {
        $prefix = 'argon2id-v1:';
        if ($this === self::PublicShare && str_starts_with($json, $prefix)) {
            $json = substr($json, strlen($prefix));
        }
        $fields = match ($this) {
            self::MemberKey => ['epk' => 32, 'kem_ct' => 1088, 'c' => 48, 'n' => 24],
            self::Root, self::PublicShare => ['c' => null, 'n' => 24],
        };
        $box = json_decode($json, true, 4);
        if (! is_array($box) || json_encode($box, JSON_UNESCAPED_SLASHES) !== $json) {
            return false;
        }
        if ($this !== self::PublicShare) {
            if (($box['suite'] ?? null) !== 1) {
                return false;
            }
            unset($box['suite']);
        }
        if (count($box) !== count($fields)) {
            return false;
        }
        foreach ($fields as $field => $length) {
            $value = $box[$field] ?? null;
            if ($length !== null) {
                if (KeyMaterial::decode($value, $length) === null) {
                    return false;
                }

                continue;
            }
            $bytes = is_string($value) ? base64_decode($value, true) : false;
            if ($bytes === false || base64_encode($bytes) !== $value) {
                return false;
            }
            if (strlen($bytes) < SODIUM_CRYPTO_SECRETBOX_MACBYTES + ($this === self::Root ? 4096 : 1)) {
                return false;
            }
        }

        return true;
    }
}
