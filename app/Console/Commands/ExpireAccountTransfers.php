<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AccountTransferObject;
use App\Models\AccountTransferRun;
use App\Models\PublicShareHandoff;
use App\Models\PublicShareStagedBlob;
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
        $failed = false;
        foreach (PublicShareHandoff::query()->where('expires_at', '<', now())->lazyById(20) as $offer) {
            try {
                while ($this->reclaimPublicBatch($offer->id)) {
                    // Finish each exact staging batch before retrying the next.
                }
            } catch (\Throwable) {
                $failed = true;
            }
        }
        $expired = AccountTransferRun::query()->where('expires_at', '<', now())->lazyById(20);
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

            $this->deleteUnownedBytes($batch);
            // Delete is idempotent on a missing object. A failed storage batch
            // keeps its reservations and can retry even after a partial unlink.
            $objects->whereIn('blob', $batch->pluck('blob'))->delete();

            return true;
        });
    }

    private function reclaimPublicBatch(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $offer = PublicShareHandoff::query()->whereKey($id)->where('expires_at', '<', now())->lockForUpdate()->first();
            if ($offer === null) {
                return false;
            }

            $staged = PublicShareStagedBlob::query()->where('handoff_id', $id);
            $batch = (clone $staged)->orderBy('id')->limit(self::BATCH_SIZE)->get();
            if ($batch->isEmpty()) {
                $offer->delete();

                return false;
            }
            $this->deleteUnownedBytes($batch);
            $staged->whereIn('blob', $batch->pluck('blob'))->delete();

            return true;
        });
    }

    /** @param iterable<AccountTransferObject|PublicShareStagedBlob> $batch */
    private function deleteUnownedBytes(iterable $batch): void
    {
        $byModule = [];
        $paths = [];
        foreach ($batch as $row) {
            if (! Str::isUuid($row->blob)) {
                throw new \RuntimeException('Invalid transfer object id.');
            }
            $byModule[$row->module][] = $row->blob;
            $paths[] = BlobRegistry::prefix($row->module).'/'.$row->blob;
        }
        foreach ($byModule as $module => $ids) {
            $ledger = BlobRegistry::model($module);
            if ($ledger::query()->whereIn('blob', $ids)->exists()) {
                throw new \RuntimeException('An expired transfer object has an ownership record.');
            }
        }
        foreach ($batch as $row) {
            if ($row instanceof AccountTransferObject) {
                AccountTransferMultipart::abort($row);
            }
        }
        if (! BlobStore::disk()->delete($paths)) {
            throw new \RuntimeException('The staging objects could not be reclaimed.');
        }
    }
}
