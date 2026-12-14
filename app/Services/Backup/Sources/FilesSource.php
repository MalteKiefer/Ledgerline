<?php

declare(strict_types=1);

namespace App\Services\Backup\Sources;

use App\Models\FileBlob;

/** Archive the client-encrypted blobs under the files/ prefix. */
final class FilesSource extends DiskArchiveSource implements MirrorableSource
{
    protected function prefix(): string
    {
        return 'files';
    }

    public function diskPrefix(): string
    {
        return 'files';
    }

    public function ledgerModel(): string
    {
        return FileBlob::class;
    }
}
