<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MailBlob;
use App\Models\MailMessage;
use App\Support\BlobAudit;
use App\Support\BlobStore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Reclaim old ledger entries whose ids have no matching archive message.
 * Trashed messages remain part of the archive and keep their ciphertext.
 */
class SweepOrphanMailBlobs extends SweepOrphanBlobs
{
    protected $signature = 'mail:sweep-orphans';

    protected $description = 'Reclaim stored mail blob bytes on disk that no archived message references';

    protected function prefix(): string
    {
        return 'mail';
    }

    protected function blobModel(): string
    {
        return MailBlob::class;
    }

    protected function configNs(): string
    {
        return 'mail_archive';
    }

    protected function protectedIds(array $ids): array
    {
        return array_values(array_filter(MailMessage::query()->whereIn('id', $ids)->pluck('id')->all(), 'is_string'));
    }

    public function handle(): int
    {
        $disk = BlobStore::disk();
        $grace = config('mail_archive.blob_orphan_grace_hours', 24);
        $cutoff = Carbon::now()->subHours(is_numeric($grace) ? (int) $grace : 24);

        $swept = 0;

        MailBlob::query()
            ->where('created_at', '<', $cutoff)
            ->orderBy('blob')
            ->chunkById(500, function ($blobs) use ($disk, &$swept): void {
                $ids = $blobs->pluck('blob')->all();
                $referenced = MailMessage::query()
                    ->whereIn('id', $ids)
                    ->pluck('id')
                    ->flip();

                $orphanIds = [];
                foreach ($blobs as $blob) {
                    if (isset($referenced[$blob->blob])) {
                        continue;
                    }

                    if (is_string($blob->blob) && Str::isUuid($blob->blob)) {
                        if (! $disk->delete('mail/'.$blob->blob)) {
                            continue;
                        }
                        $orphanIds[] = $blob->blob;
                    }
                    $swept++;
                    BlobAudit::record('sweep_delete', 'mail', [
                        'blob' => $blob->blob,
                        'source' => 'command',
                        'reason' => 'orphan_sweep',
                    ]);
                }

                if ($orphanIds !== []) {
                    MailBlob::query()->whereIn('blob', $orphanIds)->delete();
                }
            }, 'blob');

        $this->info("Swept {$swept} unreferenced mail blob(s).");

        return parent::handle();
    }
}
