<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Hash Driver
    |--------------------------------------------------------------------------
    |
    | Argon2id protects account login passwords. Vault passphrases and public
    | share passwords stay on the client and are never submitted for hashing.
    |
    | Supported: "bcrypt", "argon", "argon2id"
    |
    */

    'driver' => env('HASH_DRIVER', 'argon2id'),

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        'verify' => env('HASH_VERIFY', true),
        'limit' => env('BCRYPT_LIMIT', null),
    ],

    /*
    |--------------------------------------------------------------------------
    | Argon Options
    |--------------------------------------------------------------------------
    |
    | Calibrated per spec §5/§24 to land in the ~500ms–1000ms range on the
    | production server hardware. Starting point: memory 65536 KiB (64 MiB),
    | time 4 iterations, threads 1. These are conservative libsodium-friendly
    | defaults; re-measure with `password_hash('x', PASSWORD_ARGON2ID, [...])`
    | on the target host and tune the env overrides if the timing drifts.
    |
    */

    'argon' => [
        'memory' => env('ARGON_MEMORY', 65536),
        'threads' => env('ARGON_THREADS', 1),
        'time' => env('ARGON_TIME', 4),
        'verify' => env('HASH_VERIFY', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rehash On Login
    |--------------------------------------------------------------------------
    |
    | Update login hashes when the configured parameters change.
    |
    */

    'rehash_on_login' => true,

];
