<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\VaultRole;
use App\Http\Requests\Vault\CreateMemberRequest;
use App\Http\Requests\Vault\UpdateMemberRequest;
use App\Models\AuditLog;
use App\Models\SharedVault;
use App\Models\SharedVaultMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manages membership rows in shared password-Tresore.
 *
 * Membership lifecycle:
 *   index   → list all active members with their public keys (manage-gated)
 *   create  → pending  (manager invites a user; client supplies the vault key
 *                        wrapped for the recipient's x25519 public key)
 *   accept  → active   (only the invited user may accept their own invitation)
 *   update  → role change (manager only; self-change blocked by UpdateMemberRequest)
 *   destroy → row deleted (manager only)
 */
class SharedVaultMemberController extends Controller
{
    /**
     * List all members of the vault with their public keys.
     *
     * Manage-gated. Returns id, user_id, role, status, recipient_fingerprint,
     * and the user's x25519 public key. wrapped_vault_key is intentionally
     * excluded (the key material is per-recipient ciphertext that only the
     * client that generated it would need).
     */
    public function index(Request $request, SharedVault $vault): JsonResponse
    {
        $this->authorize('manage', $vault);

        $members = $vault->members()
            ->with('user:id,name,email,x25519_public_key,mlkem_public_key')
            ->get()
            ->map(fn (SharedVaultMember $m) => [
                'id' => $m->id,
                'user_id' => $m->user_id,
                'name' => $m->user?->name,
                'email' => $m->user?->email,
                'role' => $m->role->value,
                'status' => $m->status,
                'recipient_fingerprint' => $m->recipient_fingerprint,
                'public_key' => $m->user?->x25519_public_key,
                // Store v3 (§6.3): needed to re-wrap VK_vault to each member on rotate.
                'mlkem_public_key' => $m->user?->mlkem_public_key,
            ]);

        return response()->json($members);
    }

    /**
     * Add a pending member to the vault.
     *
     * Authorization and role-rank validation are handled by CreateMemberRequest.
     * vault_id is taken from the route, not from request input.
     */
    public function store(CreateMemberRequest $request, SharedVault $vault): JsonResponse
    {
        $data = $request->validated();

        $conflict = DB::transaction(function () use ($request, $vault, $data): ?int {
            $store = $vault->store()->lockForUpdate()->firstOrFail();
            $this->authorize('manage', $vault);

            // A key wrapped before a rotation must not be used by a new invite.
            $version = (int) $store->version;
            if ($version !== $request->integer('expected_version')) {
                return $version;
            }

            if ($vault->members()->where('user_id', $request->integer('user_id'))->exists()) {
                throw ValidationException::withMessages([
                    'user_id' => (string) __('validation.unique', ['attribute' => 'user id']),
                ]);
            }

            SharedVaultMember::create([
                'vault_id' => $vault->id,
                'user_id' => $data['user_id'],
                'role' => $data['role'],
                'status' => 'pending',
                'wrapped_vault_key' => $data['wrapped_vault_key'],
                'recipient_fingerprint' => $data['recipient_fingerprint'] ?? null,
            ]);

            return null;
        });

        if ($conflict !== null) {
            return response()->json(['error' => 'version_conflict', 'version' => $conflict], 409);
        }

        AuditLog::record('vault.member.invited', $vault, [
            'invited_user_id' => $request->integer('user_id'),
            'role' => $request->string('role')->value(),
        ]);

        return response()->json(['ok' => true], 201);
    }

    /**
     * Accept a pending vault invitation.
     *
     * Only the invited user (whose user_id matches the member row) may accept.
     * The member must belong to the route-bound vault.
     */
    public function accept(Request $request, SharedVault $vault, SharedVaultMember $member): JsonResponse
    {
        // Cross-vault isolation: the member row must belong to this vault.
        $this->ensureMemberOfVault($member, $vault);

        // Only the target user may accept their own invitation.
        abort_unless((int) $member->user_id === (int) Auth::id(), 403);

        DB::transaction(function () use ($vault, $member): void {
            $vault->store()->lockForUpdate()->firstOrFail();
            $row = $vault->members()->whereKey($member->id)->firstOrFail();
            abort_unless($row->status === 'pending', 422);

            $row->status = 'active';
            $row->save();
        });

        AuditLog::record('vault.member.accepted', $vault);

        return response()->json(['ok' => true]);
    }

    /**
     * Update a member's role.
     *
     * Authorization, role-rank validation and self-change guard are handled
     * by UpdateMemberRequest. The member must belong to the route-bound vault.
     */
    public function update(UpdateMemberRequest $request, SharedVault $vault, SharedVaultMember $member): JsonResponse
    {
        // Cross-vault isolation.
        $this->ensureMemberOfVault($member, $vault);

        // The owner's role is fixed at manager — a co-manager must not be able to
        // demote the owner (which would strip their control of their own vault).
        abort_if((int) $member->user_id === (int) $vault->owner_id, 403);

        $role = $request->validated()['role'];
        $newRole = VaultRole::from(is_string($role) ? $role : '');
        DB::transaction(function () use ($vault, $member, $newRole): void {
            $vault->store()->lockForUpdate()->firstOrFail();
            $this->authorize('manage', $vault);
            $row = $vault->members()->whereKey($member->id)->firstOrFail();
            $vault->refresh();
            abort_if((int) $row->user_id === (int) $vault->owner_id, 403);
            $row->role = $newRole;
            $row->save();
        });

        AuditLog::record('vault.member.role_changed', $vault, [
            'member_id' => (int) $member->id,
            'new_role' => $newRole->value,
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * Remove a member from the vault.
     *
     * Requires the `manage` ability on the vault. The member must belong to
     * this vault (cross-vault isolation).
     */
    public function destroy(Request $request, SharedVault $vault, SharedVaultMember $member): JsonResponse
    {
        $this->authorize('manage', $vault);

        // Cross-vault isolation.
        $this->ensureMemberOfVault($member, $vault);

        // The owner can never be removed from their own vault.
        abort_if((int) $member->user_id === (int) $vault->owner_id, 403);

        $memberId = (int) $member->id;
        DB::transaction(function () use ($vault, $memberId): void {
            $vault->store()->lockForUpdate()->firstOrFail();
            $this->authorize('manage', $vault);
            $row = $vault->members()->whereKey($memberId)->firstOrFail();

            // Active members may only be removed by atomically rotating the key.
            abort_unless($row->status === 'pending', 422, __('vault.remove_active_via_rotate'));
            $row->delete();
        });

        AuditLog::record('vault.member.removed', $vault, ['member_id' => $memberId]);

        return response()->json(['ok' => true]);
    }

    private function ensureMemberOfVault(SharedVaultMember $member, SharedVault $vault): void
    {
        if ($member->vault_id !== $vault->id) {
            abort(404);
        }
    }
}
