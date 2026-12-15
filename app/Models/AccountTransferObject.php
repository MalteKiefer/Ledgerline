<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $blob
 * @property string $run_id
 * @property string $module
 * @property int $size
 * @property bool $ready
 * @property string|null $multipart_upload_id
 */
final class AccountTransferObject extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $primaryKey = 'blob';

    protected $fillable = ['blob', 'run_id', 'module', 'size', 'ready', 'multipart_upload_id'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'ready' => 'boolean'];
    }
}
