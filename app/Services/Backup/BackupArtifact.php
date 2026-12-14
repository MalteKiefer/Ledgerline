<?php

declare(strict_types=1);

namespace App\Services\Backup;

use Generator;

/** A single-use gzip stream. Reading the last byte also checks the producer's exit status. */
final readonly class BackupArtifact
{
    /** @param  iterable<string>  $contents */
    public function __construct(
        private iterable $contents,
        public string $extension,
    ) {}

    /** @return Generator<int, string> */
    public function chunks(): Generator
    {
        $encoder = deflate_init(ZLIB_ENCODING_GZIP);
        if ($encoder === false) {
            throw new BackupFailure('Could not initialize gzip.');
        }
        foreach ($this->contents as $chunk) {
            $data = deflate_add($encoder, $chunk, ZLIB_NO_FLUSH);
            if ($data === false) {
                throw new BackupFailure('Compression failed.');
            }
            if ($data !== '') {
                yield $data;
            }
        }
        $tail = deflate_add($encoder, '', ZLIB_FINISH);
        if ($tail === false) {
            throw new BackupFailure('Could not finish gzip.');
        }
        yield $tail;
    }

    /**
     * @param  resource  $stream
     * @return Generator<int, string>
     */
    public static function read($stream, ?int $expected = null): Generator
    {
        $total = 0;
        while (! feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                throw new BackupFailure('Source stream read failed.');
            }
            if ($chunk !== '') {
                $total += strlen($chunk);
                yield $chunk;
            }
        }
        if ($expected !== null && $total !== $expected) {
            throw new BackupFailure('Source size changed during backup.');
        }
    }
}
