<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $public_share_id
 * @property string $module
 * @property string $ref
 * @property string $blob
 */
#[Fillable(['public_share_id', 'module', 'ref', 'blob'])]
final class PublicShareBlobBinding extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['public_share_id' => 'integer'];
    }
}
