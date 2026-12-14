<?php

declare(strict_types=1);

namespace App\Services\Backup;

use RuntimeException;

/** Operator-safe errors only. Never include driver output, paths or user input. */
final class BackupFailure extends RuntimeException {}
