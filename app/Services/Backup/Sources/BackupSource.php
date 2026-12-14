<?php

declare(strict_types=1);

namespace App\Services\Backup\Sources;

use App\Services\Backup\BackupArtifact;

interface BackupSource
{
    public function build(): BackupArtifact;
}
