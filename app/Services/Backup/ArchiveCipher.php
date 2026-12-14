<?php

declare(strict_types=1);

namespace App\Services\Backup;

use Generator;
use RuntimeException;

/**
 * Streaming symmetric encryption for backup archives.
 *
 * A passphrase is stretched to a key with libsodium's Argon2id (crypto_pwhash),
 * then the file is encrypted chunk-by-chunk with an authenticated secretstream
 * (XChaCha20-Poly1305) so arbitrarily large archives never sit fully in memory.
 * The output is: magic | salt | stream-header | framed(ciphertext-chunks).
 *
 * This protects the archive at rest on the remote destination so a backup
 * passphrase alone can decrypt a downloaded archive with `backups:decrypt`.
 */
final class ArchiveCipher
{
    /** Legacy format: MODERATE KDF params, not stored in the header. */
    private const MAGIC_V1 = "LLBK1\0";

    /** Current format: KDF opslimit + memlimit are stored so they can be raised
     *  without breaking older archives. */
    private const MAGIC_V2 = "LLBK2\0";

    private const CHUNK = 65536; // plaintext bytes per secretstream chunk

    public function encryptFile(string $inPath, string $outPath, string $passphrase): void
    {
        $this->transform($inPath, $outPath, $passphrase, true);
    }

    public function decryptFile(string $inPath, string $outPath, string $passphrase): void
    {
        $this->transform($inPath, $outPath, $passphrase, false);
    }

    private function transform(string $inPath, string $outPath, string $passphrase, bool $encrypt): void
    {
        $in = $this->open($inPath, 'rb');
        try {
            $out = $this->open($outPath, 'wb');
            $chunks = $encrypt
                ? $this->encrypt(BackupArtifact::read($in), $passphrase)
                : $this->decrypt(new ArchiveReader($in), $passphrase);
            foreach ($chunks as $chunk) {
                $this->write($out, $chunk);
            }
        } finally {
            fclose($in);
            if (isset($out)) {
                fclose($out);
            }
        }
    }

    /**
     * @param  iterable<string>  $chunks
     * @return Generator<int, string>
     */
    public function encrypt(iterable $chunks, #[\SensitiveParameter] string $passphrase): Generator
    {
        $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_SENSITIVE;
        $mem = SODIUM_CRYPTO_PWHASH_MEMLIMIT_SENSITIVE;
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $key = $this->deriveKey($passphrase, $salt, $ops, $mem);
        [$state, $header] = $this->initPush($key);
        sodium_memzero($key);
        yield self::MAGIC_V2.pack('NN', $ops, $mem).$salt.$header;

        foreach ($chunks as $data) {
            for ($offset = 0; $offset < strlen($data); $offset += self::CHUNK) {
                $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, substr($data, $offset, self::CHUNK));
                yield pack('N', strlen($cipher)).$cipher;
            }
        }
        $final = sodium_crypto_secretstream_xchacha20poly1305_push($state, '', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        yield pack('N', strlen($final)).$final;
    }

    /** @return Generator<int, string> */
    public function decrypt(ArchiveReader $in, #[\SensitiveParameter] string $passphrase): Generator
    {
        $magic = $in->exact(strlen(self::MAGIC_V2));
        if ($magic === self::MAGIC_V2) {
            $ops = $in->uint32();
            $mem = $in->uint32();
            if ($ops > SODIUM_CRYPTO_PWHASH_OPSLIMIT_SENSITIVE || $mem > SODIUM_CRYPTO_PWHASH_MEMLIMIT_SENSITIVE) {
                throw new BackupFailure('Invalid archive KDF parameters.');
            }
        } elseif ($magic === self::MAGIC_V1) {
            $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE;
            $mem = SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE;
        } else {
            throw new BackupFailure('Not a Ledgerline backup archive.');
        }
        $salt = $in->exact(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $header = $in->exact(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        $key = $this->deriveKey($passphrase, $salt, $ops, $mem);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        sodium_memzero($key);
        while (true) {
            $length = $in->uint32();
            if ($length < 1 || $length > self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                throw new BackupFailure('Invalid encrypted frame length.');
            }
            $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $in->exact($length));
            if ($result === false || ! is_string($result[0])) {
                throw new BackupFailure('Wrong passphrase or corrupt archive.');
            }
            if ($result[0] !== '') {
                yield $result[0];
            }
            if ($result[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                if ($in->read(1) !== '') {
                    throw new BackupFailure('Trailing bytes after final frame.');
                }

                return;
            }
        }
    }

    private function deriveKey(string $passphrase, string $salt, int $opslimit, int $memlimit): string
    {
        return sodium_crypto_pwhash(
            SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,
            $passphrase,
            $salt,
            $opslimit,
            $memlimit,
        );
    }

    /** @return array{0: string, 1: string} [state, header] */
    private function initPush(string $key): array
    {
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $encState = $state[0] ?? null;
        $header = $state[1] ?? null;
        if (! is_string($encState) || ! is_string($header)) {
            throw new RuntimeException('Failed to initialize archive encryption.');
        }

        return [$encState, $header];
    }

    /**
     * Write exactly $data or throw: a short/failed write would silently
     * truncate the archive, only to be discovered as corruption at restore.
     *
     * @param  resource  $out
     */
    private function write($out, string $data): void
    {
        $expected = strlen($data);
        if ($expected === 0) {
            return;
        }
        $written = fwrite($out, $data);
        if ($written === false || $written !== $expected) {
            throw new RuntimeException('Short write while encrypting/decrypting the archive.');
        }
    }

    /** @return resource */
    private function open(string $path, string $mode)
    {
        $handle = @fopen($path, $mode);
        if ($handle === false) {
            throw new RuntimeException("Cannot open {$path}.");
        }

        return $handle;
    }
}
