<?php

declare(strict_types=1);

namespace Tests\Concerns;

trait CreatesIdentityPayload
{
    /** @return array<string,string> */
    private function identityPayload(?string $publicKey = null): array
    {
        $ec = $publicKey ?? random_bytes(32);
        $pq = random_bytes(1184);
        $wrap = static fn (int $length): string => json_encode([
            'n' => base64_encode(random_bytes(24)), 'c' => base64_encode(random_bytes($length === 32 ? 48 : 80)),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return [
            'public_key' => base64_encode($ec),
            'mlkem_public_key' => base64_encode($pq),
            'wrapped_secret_key' => $wrap(32),
            'wrapped_mlkem_secret_key' => $wrap(64),
            'fingerprint' => bin2hex(sodium_crypto_generichash($ec.$pq, '', 16)),
        ];
    }
}
