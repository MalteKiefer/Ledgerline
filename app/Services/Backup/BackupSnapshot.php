<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Models\BackupJob;
use App\Support\BlobRegistry;
use App\Support\BlobStore;
use Illuminate\Database\ConnectionInterface;

/**
 * Expected immutable objects from the same database snapshot as the dump.
 * Indexes spool to disk and remain usable after the snapshot transaction closes.
 *
 * @phpstan-type Inventory array{files: BackupIndex, delta: BackupIndex, bytes: int, cursor: ?string}
 */
final class BackupSnapshot
{
    /** @var array<string, Inventory> */
    private array $inventories = [];

    /** @param  callable(): void  $checkCancel */
    public function capture(ConnectionInterface $connection, BackupJob $job, callable $checkCancel): void
    {
        foreach (BlobRegistry::modules() as $module) {
            $checkCancel();
            $model = BlobRegistry::model($module);
            $prefix = BlobRegistry::prefix($module);
            $ledger = $connection->table((new $model)->getTable());
            $cursor = $ledger->max('created_at');
            $since = $job->mirror_checkpoints[$module]['cursor'] ?? null;
            $files = new BackupIndex;
            $delta = new BackupIndex;
            $bytes = 0;
            foreach ($ledger->select('blob', 'size', 'created_at')->lazyById(1000, 'blob') as $offset => $row) {
                if ($offset % 1000 === 0) {
                    $checkCancel();
                }
                if (! is_string($row->blob)) {
                    throw new BackupFailure('Invalid blob ledger entry.');
                }
                $path = $prefix.'/'.$row->blob;
                $size = is_numeric($row->size) ? (int) $row->size : BlobStore::disk()->size($path);
                $files->add($path, $size);
                $bytes += $size;
                // Timestamp representations come from the same database column.
                // Include the entire last interval because some ledgers round to the hour.
                if (is_string($since) && is_string($row->created_at) && $row->created_at >= $since) {
                    $delta->add($row->blob, $size);
                }
            }
            $this->inventories[$module] = ['files' => $files, 'delta' => $delta, 'bytes' => $bytes, 'cursor' => is_string($cursor) ? $cursor : null];
        }
    }

    /** @return Inventory */
    public function inventory(string $module): array
    {
        return $this->inventories[$module] ?? throw new BackupFailure('The database snapshot is missing a source inventory.');
    }
}
