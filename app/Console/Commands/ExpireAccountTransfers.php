<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AccountTransferObject;
use App\Models\AccountTransferRun;
use App\Models\PublicShareHandoff;
use App\Support\AccountTransferMultipart;
use App\Support\BlobRegistry;
use App\Support\BlobStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ExpireAccountTransfers extends Command
{
    private const BATCH_SIZE = 100;

    protected $signature = 'account-transfer:expire';

    protected $description = 'Reclaim expired encrypted staging objects and transfer receipts';

    public function handle(): int
    {
        PublicShareHandoff::query()->where('expires_at', '<', now())->delete();
        $expired = AccountTransferRun::query()->where('expires_at', '<', now())->lazyById(20);
        $failed = false;
        foreach ($expired as $run) {
            try {
                $this->expire($run->id);
            } catch (\Throwable) {
                // Keep reservations on storage failures so the same bounded
                // cleanup can retry without opening a fresh staging allocation.
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function expire(string $id): void
    {
        while ($this->reclaimBatch($id)) {
            // Commit each batch before locking the next one.
        }
    }

    private function reclaimBatch(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $run = AccountTransferRun::query()->whereKey($id)->where('expires_at', '<', now())->lockForUpdate()->first();
            if ($run === null) {
                return false;
            }

            $objects = AccountTransferObject::query()->where('run_id', $id);
            if ($run->completed_at !== null) {
                $run->delete();

                return false;
            }

            $batch = (clone $objects)->orderBy('blob')->limit(self::BATCH_SIZE)->get();
            if ($batch->isEmpty()) {
                $run->delete();

                return false;
            }

            $paths = [];
            foreach ($batch->groupBy('module') as $module => $group) {
                $blobs = $group->pluck('blob')->all();
                $ledger = BlobRegistry::model($module);
                if ($ledger::query()->whereIn('blob', $blobs)->exists()) {
                    throw new \RuntimeException('An expired transfer object has an ownership record.');
                }
                foreach ($blobs as $blob) {
                    if (! Str::isUuid($blob)) {
                        throw new \RuntimeException('Invalid transfer object id.');
                    }
                    $paths[] = BlobRegistry::prefix($module).'/'.$blob;
                }
            }
            foreach ($batch as $object) {
                AccountTransferMultipart::abort($object);
            }
            if (! BlobStore::disk()->delete($paths)) {
                throw new \RuntimeException('The staging objects could not be reclaimed.');
            }
            // Delete is idempotent on a missing object. A failed storage batch
            // keeps its reservations and can retry even after a partial unlink.
            $objects->whereIn('blob', $batch->pluck('blob'))->delete();

            return true;
        });
    }
}
