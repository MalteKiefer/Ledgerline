<?php

declare(strict_types=1);

use App\Services\Backup\BackupIndex;

require __DIR__.'/../../vendor/autoload.php';

// Fixed logical payload. Only metadata is touched during this reconcile drill.
foreach ([10000, 100000, 1000000] as $count) {
    $source = new BackupIndex;
    $dest = new BackupIndex;
    $bytes = intdiv(1000000000, $count);
    $start = hrtime(true);
    memory_reset_peak_usage();
    for ($i = 0; $i < $count; $i++) {
        $key = 'gallery/'.hash('sha256', (string) $i);
        $source->add($key, $bytes);
        $dest->add($key, $bytes);
    }
    $total = 0;
    foreach ($source as $key => $size) {
        if ($dest->size($key) !== $size) {
            throw new RuntimeException('Mirror index mismatch.');
        }
        $total += $size;
    }
    if ($total !== 1000000000 || count($source) !== $count || count($dest) !== $count) {
        throw new RuntimeException('Incomplete mirror index.');
    }
    printf("%d objects, %.2fs, peak PHP heap %.1f MiB\n", $count, (hrtime(true) - $start) / 1e9, memory_get_peak_usage(true) / 1048576);
    unset($source, $dest);
}
