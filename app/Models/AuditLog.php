<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * One append-only security audit entry (a login, a privileged action, a
 * settings change). Rows are never updated: the trail is tamper-evident by
 * construction — mutating an existing row throws.
 *
 * @property int $id
 * @property ?int $user_id
 * @property string $action
 * @property ?string $subject_type
 * @property ?string $subject_id
 * @property ?string $ip
 * @property ?string $user_agent
 * @property array<string, mixed>|null $meta
 * @property Carbon $created_at
 */
#[Fillable([
    'user_id', 'action', 'subject_type', 'subject_id', 'ip', 'user_agent', 'meta', 'created_at',
])]
class AuditLog extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Append-only: block any in-place mutation of an existing entry.
        static::updating(function (): void {
            throw new RuntimeException('Audit log entries are append-only.');
        });
    }

    /**
     * Record one audit entry for the current actor + request. Best-effort: an
     * audit-write failure must never break the action being audited.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function record(string $action, ?Model $subject = null, array $meta = [], ?int $userId = null): void
    {
        try {
            $request = request();
            // Only operational metadata is allowed. Free-form labels, request
            // bodies, headers and client-supplied key material stay out.
            $meta = Arr::only($meta, $action === 'store.size_regression' ? [
                'module', 'from_version', 'to_version', 'from_bytes', 'to_bytes',
            ] : [
                'public_computer', 'forced', 'group', 'user_id', 'ttl_hours', 'emailed',
                'invited_user_id', 'role', 'member_id', 'new_role', 'kind', 'has_password',
                'removed_member_id', 'remaining_members', 'vault_id', 'id', 'token_id',
                'last_used_at', 'install_hash', 'reason', 'route_group', 'status', 'via',
                'cap', 'idle_days', 'grace_minutes', 'wipe_requested_at', 'enforced_by',
                'old_ip', 'new_ip', 'changes',
            ]);
            if (isset($meta['token_id']) && ! is_numeric($meta['token_id'])) {
                unset($meta['token_id']);
            }
            if (isset($meta['changes'])) {
                $meta['changes'] = is_array($meta['changes'])
                    ? Arr::only($meta['changes'], ['vault_remember_days', 'vault_public_idle_minutes', 'max_connected_devices'])
                    : [];
            }
            static::create([
                'user_id' => $userId ?? Auth::id(),
                'action' => $action,
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => is_scalar($subject?->getKey()) ? (string) $subject->getKey() : null,
                'ip' => $request->ip(),
                'meta' => $meta !== [] ? $meta : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // Swallow — auditing is observational and must not fail the operation.
        }
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
