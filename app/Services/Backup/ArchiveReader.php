<?php

declare(strict_types=1);

namespace App\Services\Backup;

use Generator;
use HashContext;

/** Single pass over a possibly non-seekable object, hashing the exact stored bytes. */
final class ArchiveReader
{
    private HashContext $hash;

    public int $bytes = 0;

    /** @param  resource  $stream */
    public function __construct(private $stream)
    {
        $this->hash = hash_init('sha256');
    }

    public function digest(): string
    {
        return hash_final($this->hash);
    }

    /** @return Generator<int, string> */
    public function chunks(): Generator
    {
        while (($chunk = $this->read(65536)) !== '') {
            yield $chunk;
        }
    }

    public function exact(int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = $this->read($length - strlen($data));
            if ($chunk === '') {
                throw new BackupFailure('Truncated backup archive.');
            }
            $data .= $chunk;
        }

        return $data;
    }

    public function uint32(): int
    {
        $value = unpack('N', $this->exact(4));
        if ($value === false || ! is_int($value[1] ?? null)) {
            throw new BackupFailure('Invalid archive header.');
        }

        return $value[1];
    }

    public function read(int $length): string
    {
        if ($length < 1) {
            throw new BackupFailure('Invalid read length.');
        }
        $data = fread($this->stream, $length);
        if ($data === false || ($data === '' && ! feof($this->stream))) {
            throw new BackupFailure('Archive read failed.');
        }
        $this->bytes += strlen($data);
        hash_update($this->hash, $data);

        return $data;
    }
}
