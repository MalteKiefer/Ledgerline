<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $module
 * @property string $ref
 * @property string $blob
 * @property string $source_blob
 * @property int $size
 */
#[Fillable(['handoff_id', 'module', 'ref', 'blob', 'source_blob', 'size', 'copied'])]
final class PublicShareStagedBlob extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['size' => 'integer', 'copied' => 'boolean'];
    }
}
