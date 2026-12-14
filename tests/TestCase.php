<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\InteractsWithTeams;

abstract class TestCase extends BaseTestCase
{
    use InteractsWithTeams;

    // actingAs bypasses SessionGuard::login. Stamp the same fingerprint on a
    // simulated login and avoid carrying Sanctum's guard across test requests.
    public function be(Authenticatable $user, $guard = null)
    {
        $guard ??= 'web';
        parent::be($user, $guard);
        if ($guard === 'web' && $user->getAuthPassword()) {
            $this->withSession(['password_hash_web' => auth('web')->hashPasswordForCookie($user->getAuthPassword())]);
        }

        return $this;
    }

    protected static function sealed(string $value, bool $public = false): string
    {
        $nonce = substr(hash('sha256', $value, true), 0, 24);
        $plain = $public ? $value : str_pad($value, 4096);
        $cipher = sodium_crypto_secretbox($plain, $nonce, str_repeat(chr(0), 32));

        return json_encode(($public ? [] : ['suite' => 1]) + ['c' => base64_encode($cipher), 'n' => base64_encode($nonce)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    protected static function memberKey(string $fixture): string
    {
        $box = ['suite' => 1];
        foreach (['epk' => 32, 'kem_ct' => 1088, 'c' => 48, 'n' => 24] as $field => $length) {
            $box[$field] = base64_encode(substr(str_repeat(hash('sha256', $field.$fixture, true), 34), 0, $length));
        }

        return json_encode($box, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    protected static function sealedUpload(int $kb): UploadedFile
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push(random_bytes(32));
        $frame = sodium_crypto_secretstream_xchacha20poly1305_push($state, random_bytes($kb * 1024 - 45), '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);

        return UploadedFile::fake()->createWithContent('blob.enc', $header.pack('V', strlen($frame)).$frame);
    }
}
