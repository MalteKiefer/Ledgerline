<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\VaultRole;
use App\Models\AuditLog;
use App\Models\SharedVault;
use App\Models\SharedVaultMember;
use App\Models\SharedVaultStore;
use App\Models\User;
use App\Rules\SealedPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Manages shared password-Tresor containers.
 *
 * Create: the owner's wrapped vault key is captured up-front; an empty sealed
 * store and an active manager membership are created atomically. The owner is
 * stamped by the SharedVault creating-hook — not from request input.
 *
 * Index: returns the authenticated user's vault memberships (all statuses)
 * including the per-vault wrapped key so the client can unlock each vault it
 * has been invited to.
 *
 * ResolveRecipient: a manage-gated lookup that returns a recipient's x25519
 * public key and fingerprint so the inviting client can wrap the vault key for
 * them before calling the members endpoint. Returns a uniform 422 for both
 * "user not found" and "user has no key" to avoid enumerating user existence.
 *
 * Rotate: atomically removes one member, re-wraps the vault key for remaining
 * active members, and bumps the sealed manifest — all in a single transaction
 * with optimistic-concurrency version check.
 *
 * Destroy: deletes the vault and cascades to store + members (manager only).
 */
class SharedVaultController extends Controller
{
    /**
     * Create a new shared vault and return its id (201).
     *
     * In a single DB transaction:
     *   1. Create the SharedVault (owner stamped by model hook, not fillable).
     *   2. Create an empty SharedVaultStore at version 0.
     *   3. Create the owner's active manager membership with the provided
     *      wrapped vault key.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'wrapped_vault_key' => ['bail', 'required', 'string', 'max:2048', SealedPayload::MemberKey],
        ]);

        $wrappedVaultKey = $request->string('wrapped_vault_key')->value();

        // Validate kind explicitly so the controller always returns JSON for
        // this endpoint (ValidationException on web routes redirects; abort
        // emits the exact status code regardless of Accept header).
        $kind = $request->input('kind', 'password');
        if (! in_array($kind, ['password', 'folder', 'calendar'], true)) {
            abort(422, 'The selected kind is invalid.');
        }

        $vault = DB::transaction(function () use ($wrappedVaultKey, $request, $kind): SharedVault {
            $vault = new SharedVault;
            $vault->kind = $kind; // server-assigned; not mass-assignable
            $vault->save();

            SharedVaultStore::create([
                'vault_id' => $vault->id,
                'version' => 0,
            ]);

            SharedVaultMember::create([
                'vault_id' => $vault->id,
                'user_id' => $this->requireUser($request)->id,
                'role' => VaultRole::Manager->value,
                'status' => 'active',
                'wrapped_vault_key' => $wrappedVaultKey,
                'recipient_fingerprint' => null,
            ]);

            return $vault;
        });

        AuditLog::record('vault.shared.created', $vault, ['kind' => $kind]);

        return response()->json(['id' => $vault->id], 201);
    }

    /**
     * List all vault memberships (and their wrapped keys) for the current user.
     *
     * Includes pending and revoked rows so the client can render invitations.
     * The vault relation is eager-loaded to avoid N+1.
     */
    public function index(Request $request): JsonResponse
    {
        $kind = $request->query('kind');

        $memberships = $this->requireUser($request)
            ->vaultMemberships()
            ->with('vault')
            ->get()
            ->when($kind !== null, fn ($c) => $c->filter(fn (SharedVaultMember $m) => $m->vault?->kind === $kind))
            ->map(fn (SharedVaultMember $m) => [
                'id' => $m->id,
                'vault_id' => $m->vault_id,
                'kind' => $m->vault?->kind ?? 'password',
                'role' => $m->role->value,
                'status' => $m->status,
                // Whether the caller is the vault's owner (not just an invited manager).
                // Drives owner-only actions like converting a shared folder back to private.
                'owner' => $m->vault?->owner_id === $this->requireUser($request)->id,
                'wrapped_vault_key' => $m->wrapped_vault_key,
            ])
            ->values();

        return response()->json($memberships);
    }

    /**
     * Resolve a recipient by email address and return their
     * x25519 public key and fingerprint so the inviting client can wrap the
     * vault key for them (manage-gated; rate-limited via `pubkey-lookup`).
     *
     * Returns a uniform 422 for both "user not found" and "user without key"
     * to avoid leaking user existence to the caller.
     */
    public function resolveRecipient(Request $request, SharedVault $vault): JsonResponse
    {
        $this->authorize('manage', $vault);

        $request->validate([
            'identifier' => ['required', 'string'],
        ]);

        $identifier = $request->string('identifier')->value();

        /** @var User|null $recipient */
        $recipient = User::where('email', $identifier)
            ->whereNotNull('x25519_public_key')
            // Store v3 (§6.3): a recipient must also have published ML-KEM material
            // so the sender can build the hybrid wrap; otherwise treat as no key.
            ->whereNotNull('mlkem_public_key')
            ->first();

        if ($recipient === null) {
            abort(422, 'Recipient not found or has no identity key registered.');
        }

        return response()->json([
            'user_id' => $recipient->id,
            'public_key' => $recipient->x25519_public_key,
            'fingerprint' => $recipient->public_key_fingerprint,
            // ML-KEM-768 encapsulation key — needed to wrap VK_vault to this recipient.
            'mlkem_public_key' => $recipient->mlkem_public_key,
        ]);
    }

    /**
     * Atomically rotate the vault key: remove one member, update wrapped keys
     * for remaining active and invited members, and bump the sealed manifest version.
     *
     * The operation is manage-gated and uses optimistic concurrency on the
     * store version to prevent silent clobbers from concurrent writers.
     *
     * Returns 409 on version conflict (current version + sealed_manifest
     * returned so the client can re-base) or 422 for invalid member references.
     */
    public function rotate(Request $request, SharedVault $vault): JsonResponse
    {
        $this->authorize('manage', $vault);

        $manifestMax = config('vault.manifest_max_bytes');
        $request->validate([
            'sealed_manifest' => ['bail', 'required', 'string', 'max:'.(is_numeric($manifestMax) ? (int) $manifestMax : 0), SealedPayload::Root],
            'expected_version' => ['required', 'integer', 'min:0'],
            'members' => ['required', 'array'],
            'members.*.user_id' => ['required', 'integer', 'distinct'],
            'members.*.wrapped_vault_key' => ['bail', 'required', 'string', 'max:2048', SealedPayload::MemberKey],
            'remove_member_id' => ['required', 'integer'],
        ]);

        $sealedManifest = $request->string('sealed_manifest')->value();
        $expectedVersion = $request->integer('expected_version');
        $removeMemberId = $request->integer('remove_member_id');
        // Authenticated user id for the self-remove guard inside the transaction.
        $authUserId = (int) $this->requireUser($request)->id;

        // Normalise the validated members list into a typed shape for the closure.
        // The validation rules above guarantee each entry has an integer user_id
        // and a string wrapped_vault_key.
        /** @var list<array{user_id: int, wrapped_vault_key: string}> $members */
        $members = $request->collect('members')
            ->map(function ($entry): array {
                $entry = is_array($entry) ? $entry : [];

                return [
                    'user_id' => is_numeric($entry['user_id'] ?? null) ? (int) $entry['user_id'] : 0,
                    'wrapped_vault_key' => is_string($entry['wrapped_vault_key'] ?? null) ? $entry['wrapped_vault_key'] : '',
                ];
            })
            ->all();

        $result = DB::transaction(function () use ($vault, $sealedManifest, $expectedVersion, $removeMemberId, $authUserId, $members): array {
            /** @var SharedVaultStore|null $row */
            $row = SharedVaultStore::where('vault_id', $vault->id)
                ->lockForUpdate()
                ->first();

            $vault->refresh();
            $this->authorize('manage', $vault);

            // Verify remove_member_id belongs to this vault (inside the lock to prevent races).
            $removeMemberRow = SharedVaultMember::where('vault_id', $vault->id)
                ->where('id', $removeMemberId)
                ->first();

            if ($removeMemberRow === null) {
                return ['conflict' => false, 'invalid_member' => true];
            }

            // R4: A manager cannot remove themselves via rotate (checked before the
            // owner guard so the owner removing themselves still reads as self_remove).
            if ((int) $removeMemberRow->user_id === $authUserId) {
                return ['conflict' => false, 'self_remove' => true];
            }

            // The vault OWNER can never be rotated out by ANOTHER manager — without
            // this a co-manager could evict the owner from their own vault.
            if ((int) $removeMemberRow->user_id === (int) $vault->owner_id) {
                return ['conflict' => false, 'owner_protected' => true];
            }

            // Verify the removed member does not appear in the supplied members list.
            $incomingUserIds = array_column($members, 'user_id');

            if (in_array((int) $removeMemberRow->user_id, $incomingUserIds, true)) {
                return ['conflict' => false, 'removed_in_list' => true];
            }

            $current = (int) ($row?->version ?? 0);

            if ($current !== $expectedVersion) {
                return [
                    'conflict' => true,
                    'version' => $current,
                    'sealed_manifest' => $row?->sealed_manifest,
                ];
            }

            // Every remaining active or pending member needs a wrap for the new
            // key. A pending invite may be accepted immediately after rotation.
            // Compare exact sets while invitations and acceptance share this lock.
            $expectedUserIds = SharedVaultMember::where('vault_id', $vault->id)
                ->whereKeyNot($removeMemberRow->id)
                ->whereIn('status', ['active', 'pending'])
                ->pluck('user_id')
                ->map(fn ($id): int => is_numeric($id) ? (int) $id : 0)
                ->all();
            sort($expectedUserIds);
            sort($incomingUserIds);

            if ($expectedUserIds !== $incomingUserIds) {
                return [
                    'conflict' => true,
                    'version' => $current,
                    'sealed_manifest' => $row?->sealed_manifest,
                ];
            }

            // Update wrapped vault keys for the remaining members.
            foreach ($members as $entry) {
                SharedVaultMember::where('vault_id', $vault->id)
                    ->where('user_id', $entry['user_id'])
                    ->update(['wrapped_vault_key' => $entry['wrapped_vault_key']]);
            }

            // Remove the rotated-out member.
            SharedVaultMember::where('vault_id', $vault->id)
                ->where('id', $removeMemberId)
                ->delete();

            $nextVersion = $current + 1;

            SharedVaultStore::where('vault_id', $vault->id)->update([
                'sealed_manifest' => $sealedManifest,
                'version' => $nextVersion,
            ]);

            $remaining = SharedVaultMember::where('vault_id', $vault->id)->count();

            return [
                'conflict' => false,
                'version' => $nextVersion,
                'removed_member_id' => (int) $removeMemberRow->id,
                'remaining_members' => $remaining,
            ];
        });

        if ($result['conflict']) {
            return response()->json([
                'version' => $result['version'],
                'sealed_manifest' => $result['sealed_manifest'],
            ], 409);
        }

        if ($result['invalid_member'] ?? false) {
            return response()->json(['error' => 'remove_member_id not a member of this vault'], 422);
        }

        if ($result['owner_protected'] ?? false) {
            return response()->json(['error' => 'The vault owner cannot be removed'], 403);
        }

        if ($result['self_remove'] ?? false) {
            return response()->json(['error' => 'A manager cannot remove themselves via rotate'], 422);
        }

        if ($result['removed_in_list'] ?? false) {
            return response()->json(['error' => 'removed member must not appear in members list'], 422);
        }

        // Revocation: a member was cryptographically rotated out. Highest-priority
        // audit event. Meta is ids + counts only — no keys or wrapped material.
        AuditLog::record('vault.member.rotated', $vault, [
            'removed_member_id' => $result['removed_member_id'] ?? null,
            'remaining_members' => $result['remaining_members'] ?? null,
        ]);

        return response()->json(['version' => $result['version'] ?? 0]);
    }

    /**
     * Delete the vault and cascade members + store (manager only).
     *
     * Returns 204 No Content on success.
     */
    public function destroy(Request $request, SharedVault $vault): Response
    {
        DB::transaction(function () use ($request, $vault): void {
            $vault->store()->lockForUpdate()->firstOrFail();
            $vault->refresh();
            $this->authorize('manage', $vault);
            abort_unless((int) $vault->owner_id === (int) $this->requireUser($request)->id, 403);
            $vault->delete();
        });

        AuditLog::record('vault.shared.deleted', null, ['vault_id' => $vault->id]);

        return response()->noContent();
    }
}
