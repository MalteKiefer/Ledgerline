<?php

declare(strict_types=1);

namespace App\Services\Backup;

use Countable;
use Generator;
use IteratorAggregate;
use PDO;
use PDOStatement;

/**
 * Disposable index for unordered remote listings. SQLite's unnamed temporary
 * database spills to disk and is removed on close. Only opaque paths and sizes
 * are stored, never object contents.
 *
 * @implements IteratorAggregate<string, int>
 */
final class BackupIndex implements Countable, IteratorAggregate
{
    private PDO $db;

    private PDOStatement $insert;

    private PDOStatement $select;

    public function __construct()
    {
        $this->db = new PDO('sqlite:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE objects (path TEXT PRIMARY KEY, bytes INTEGER NOT NULL) WITHOUT ROWID');
        $this->db->beginTransaction();
        $this->insert = $this->db->prepare('INSERT INTO objects VALUES (?, ?)');
        $this->select = $this->db->prepare('SELECT bytes FROM objects WHERE path = ?');
    }

    public function add(string $key, int $size = 0): void
    {
        $this->insert->execute([$key, $size]);
    }

    public function size(string $key): ?int
    {
        $this->select->execute([$key]);
        $value = $this->select->fetchColumn();
        $this->select->closeCursor();

        return is_int($value) ? $value : null;
    }

    public function count(): int
    {
        $result = $this->db->query('SELECT COUNT(*) FROM objects');
        if ($result === false || ! is_int($count = $result->fetchColumn()) || $count < 0) {
            throw new BackupFailure('Unable to count backup index.');
        }

        return $count;
    }

    /** @return Generator<string, int> */
    public function getIterator(): Generator
    {
        $rows = $this->db->query('SELECT path, bytes FROM objects ORDER BY path');
        if ($rows === false) {
            throw new BackupFailure('Unable to read backup index.');
        }
        foreach ($rows as $row) {
            /** @var array{path:string,bytes:int} $row */
            yield $row['path'] => $row['bytes'];
        }
    }

    /** @return Generator<int, string> */
    public function paths(string $stripPrefix = ''): Generator
    {
        foreach ($this as $path => $_) {
            yield substr($path, strlen($stripPrefix));
        }
    }

    /** @return Generator<int, string> */
    public function inventory(): Generator
    {
        yield "Ledgerline mirror v1\n";
        foreach ($this as $path => $size) {
            yield json_encode([$path, $size], JSON_THROW_ON_ERROR)."\n";
        }
    }
}
