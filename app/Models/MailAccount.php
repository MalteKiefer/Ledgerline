<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AssignsOwner;
use Database\Factories\MailAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Legacy reference for archived messages. No server side IMAP access.
 * The old NOT NULL password column is retained only for schema compatibility.
 *
 * @property ?array<int,string> $folders
 * @property ?Carbon $backfill_since
 * @property bool $delete_after_import
 * @property bool $skip_spam
 * @property ?Carbon $last_synced_at
 * @property ?string $sync_batch_id
 * @property ?int $sync_interval_minutes
 * @property string $status
 */
#[Fillable([
    'name', 'host', 'port', 'username', 'encryption',
    'folders', 'backfill_since', 'delete_after_import', 'skip_spam', 'enabled', 'status', 'last_error', 'last_synced_at',
    'sync_interval_minutes',
])]
class MailAccount extends Model
{
    use AssignsOwner;

    /** @use HasFactory<MailAccountFactory> */
    use HasFactory;

    public const ENCRYPTIONS = ['ssl', 'tls', 'starttls', 'none'];

    public const STATUSES = ['idle', 'syncing', 'error'];

    /** @var array<string, mixed> */
    protected $attributes = ['password' => ''];

    /** @var list<string> */
    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'folders' => 'array',
            'backfill_since' => 'date',
            'delete_after_import' => 'boolean',
            'skip_spam' => 'boolean',
            'enabled' => 'boolean',
            'last_synced_at' => 'datetime',
            'sync_interval_minutes' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<MailMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(MailMessage::class, 'account_id');
    }
}
