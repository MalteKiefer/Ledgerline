<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int $user_id
 * @property Carbon $expires_at
 * @property ?Carbon $completed_at
 * @property int $store_count
 * @property int $mail_count
 */
final class AccountTransferRun extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'user_id', 'expires_at', 'completed_at', 'store_count', 'mail_count'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime', 'completed_at' => 'datetime', 'store_count' => 'integer', 'mail_count' => 'integer',
        ];
    }
}
