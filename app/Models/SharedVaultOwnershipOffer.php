<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $vault_id
 * @property int $source_id
 * @property int $target_id
 * @property int $version
 * @property string $target_key_hash
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 */
#[Fillable(['vault_id', 'source_id', 'target_id', 'version', 'target_key_hash', 'expires_at', 'accepted_at'])]
final class SharedVaultOwnershipOffer extends Model
{
    use HasUuids;
    use MassPrunable;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source_id' => 'integer',
            'target_id' => 'integer',
            'version' => 'integer',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('expires_at', '<=', now());
    }
}
