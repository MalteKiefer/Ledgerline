<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Legacy per-folder cursor. Retained for old account records.
 *
 * @property int $account_id
 * @property string $folder
 * @property ?int $uidvalidity
 * @property int $highest_uid
 * @property ?int $highmodseq
 * @property ?Carbon $updated_at
 */
#[Fillable(['account_id', 'folder', 'uidvalidity', 'highest_uid', 'highmodseq', 'updated_at'])]
class MailSyncState extends Model
{
    protected $table = 'mail_sync_state';

    public $incrementing = false;

    /** No created_at column on this table — only updated_at is tracked. */
    const CREATED_AT = null;

    protected function casts(): array
    {
        return ['updated_at' => 'datetime'];
    }

    /** @return BelongsTo<MailAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'account_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery($query)
    {
        return $query
            ->where('account_id', '=', $this->original['account_id'] ?? $this->getAttribute('account_id'))
            ->where('folder', '=', $this->original['folder'] ?? $this->getAttribute('folder'));
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query)
    {
        return $this->setKeysForSelectQuery($query);
    }
}
