<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AccountTransferObject;
use App\Models\AccountTransferRun;
use App\Support\BlobRegistry;
use App\Support\BlobStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ExpireAccountTransfers extends Command
{
    protected $signature = 'account-transfer:expire';

    protected $description = 'Reclaim expired encrypted staging objects and transfer receipts';

    public function handle(): int
    {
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
        DB::transaction(function () use ($id): void {
            $run = AccountTransferRun::query()->whereKey($id)->where('expires_at', '<', now())->lockForUpdate()->first();
            if ($run === null) {
                return;
            }
            if ($run->completed_at === null) {
                $disk = BlobStore::disk();
                foreach (AccountTransferObject::query()->where('run_id', $id)->get() as $object) {
                    if (! Str::isUuid($object->blob)) {
                        throw new \RuntimeException('Invalid transfer object id.');
                    }
                    $ledger = BlobRegistry::model($object->module);
                    if ($ledger::query()->where('blob', $object->blob)->exists()) {
                        throw new \RuntimeException('An expired transfer object has an ownership record.');
                    }
                    $path = BlobRegistry::prefix($object->module).'/'.$object->blob;
                    if ($disk->exists($path) && ! $disk->delete($path)) {
                        throw new \RuntimeException('The staging object could not be reclaimed.');
                    }
                }
            }
            $run->delete();
        });
    }
}
