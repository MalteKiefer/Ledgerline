<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int $public_share_id
 * @property int $owner_id
 * @property int $recipient_id
 * @property int $share_version
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $completed_at
 */
#[Fillable(['id', 'public_share_id', 'owner_id', 'recipient_id', 'share_version', 'expires_at', 'accepted_at'])]
final class PublicShareHandoff extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'public_share_id' => 'integer', 'owner_id' => 'integer', 'recipient_id' => 'integer',
            'share_version' => 'integer', 'expires_at' => 'datetime', 'accepted_at' => 'datetime', 'completed_at' => 'datetime',
        ];
    }
}
