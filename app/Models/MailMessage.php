<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AssignsOwner;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A message id also identifies its sealed RFC822 blob. New imports use a
 * per-vault keyed deduplication tag. Legacy archive rows may retain a public
 * digest, source folder and account reference.
 *
 * @property ?Carbon $created_at
 * @property ?Carbon $trashed_at
 * @property ?int $account_id
 */
#[Fillable(['id', 'account_id', 'folder', 'content_hash', 'size', 'sealed_key', 'envelope', 'envelope_key', 'created_at'])]
class MailMessage extends Model
{
    use AssignsOwner;

    // Never serialize the obsolete plaintext read flag from historical rows.
    protected $hidden = ['seen'];

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'trashed_at' => 'datetime'];
    }

    /** @return BelongsTo<MailAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'account_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
