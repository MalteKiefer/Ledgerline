<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\VaultRole;
use App\Models\AuditLog;
use App\Models\FileBlob;
use App\Models\SharedFolderBlob;
use App\Models\SharedVault;
use App\Models\SharedVaultMember;
use App\Models\SharedVaultOwnershipOffer;
use App\Models\User;
use App\Support\BlobWriteLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SharedVaultOwnershipController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);
        $owned = SharedVault::query()->where('owner_id', $user->id)
            ->with(['members' => fn ($query) => $query->where('user_id', '!=', $user->id)
                ->where('role', VaultRole::Manager->value)->where('status', 'active')->with('user:id,email')])
            ->orderBy('id')->get();

        $eligible = [];
        foreach ($owned as $vault) {
            foreach ($vault->members as $member) {
                if ($member->user !== null) {
                    $eligible[] = ['vault' => $vault->id, 'kind' => $vault->kind, 'member' => $member->id, 'email' => $member->user->email];
                }
            }
        }

        $offers = SharedVaultOwnershipOffer::query()->where('expires_at', '>', now())->whereNull('accepted_at')
            ->join('shared_vaults', 'shared_vaults.id', '=', 'shared_vault_ownership_offers.vault_id');
        $columns = ['shared_vault_ownership_offers.id', 'vault_id', 'kind', 'email', 'expires_at'];
        $incoming = (clone $offers)->where('target_id', $user->id)
            ->join('users', 'users.id', '=', 'shared_vault_ownership_offers.source_id')->get($columns);
        $outgoing = $offers->where('source_id', $user->id)
            ->join('users', 'users.id', '=', 'shared_vault_ownership_offers.target_id')->get($columns);

        return response()->json(['eligible' => $eligible, 'offers' => $incoming, 'outgoing' => $outgoing])
            ->header('Cache-Control', 'private, no-store');
    }

    public function offer(Request $request, SharedVault $vault): JsonResponse
    {
        $sourceId = (int) $this->requireUser($request)->id;
        abort_unless($vault->owner_id === $sourceId, 404);
        $request->validate(['member' => ['required', 'integer', 'min:1']]);

        $offer = DB::transaction(function () use ($request, $vault, $sourceId): SharedVaultOwnershipOffer {
            $store = $vault->store()->lockForUpdate()->firstOrFail();
            $vault->refresh();
            abort_unless($vault->owner_id === $sourceId, 404);
            $member = $vault->members()->whereKey($request->integer('member'))->firstOrFail();
            $target = $member->user()->firstOrFail();
            abort_unless($this->isEligible($vault, $target, $member), 422);
            abort_if((int) $member->user_id === $sourceId, 422);

            SharedVaultOwnershipOffer::query()->where('vault_id', $vault->id)->delete();

            return SharedVaultOwnershipOffer::query()->create([
                'vault_id' => $vault->id, 'source_id' => $sourceId, 'target_id' => $target->id,
                'version' => $store->version, 'target_key_hash' => hash('sha256', $member->wrapped_vault_key),
                'expires_at' => now()->addMinutes(30),
            ]);
        });

        AuditLog::record('vault.ownership.offered', $vault, ['target_id' => $offer->target_id]);

        return response()->json(['id' => $offer->id], 201)->header('Cache-Control', 'private, no-store');
    }

    public function accept(Request $request, string $offer): JsonResponse
    {
        $targetId = (int) $this->requireUser($request)->id;
        $candidate = SharedVaultOwnershipOffer::query()->where('target_id', $targetId)->whereKey($offer)->firstOrFail();
        $owners = [$candidate->source_id, $targetId];
        sort($owners);

        BlobWriteLock::run('files', $owners[0], fn () => BlobWriteLock::run('files', $owners[1],
            fn () => DB::transaction(function () use ($candidate, $targetId, $owners): void {
                $users = User::query()->whereIn('id', $owners)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $target = $users->get($targetId);
                abort_unless($target instanceof User && $users->count() === 2, 409);
                abort_if($users->contains(fn (User $u): bool => $u->getRawOriginal('purge_started_at') !== null), 409);

                $vault = SharedVault::query()->whereKey($candidate->vault_id)->firstOrFail();
                $store = $vault->store()->lockForUpdate()->firstOrFail();
                $vault->refresh();
                $offer = SharedVaultOwnershipOffer::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
                if ($offer->accepted_at !== null && $vault->owner_id === $targetId) {
                    return;
                }
                abort_if($offer->expires_at->isPast() || $offer->accepted_at !== null
                    || $vault->owner_id !== $offer->source_id || (int) $store->version !== $offer->version, 409);

                $member = $vault->members()->where('user_id', $targetId)->firstOrFail();
                abort_unless($this->isEligible($vault, $target, $member)
                    && hash_equals($offer->target_key_hash, hash('sha256', $member->wrapped_vault_key)), 409);

                $objects = SharedFolderBlob::query()->where('vault_id', $vault->id);
                $incoming = (int) (clone $objects)->sum('size');
                $limit = $target->effectiveFilesQuotaMb();
                if ($incoming > 0 && $limit > 0) {
                    $used = (int) FileBlob::query()->where('user_id', $targetId)->sum('size')
                        + (int) SharedFolderBlob::query()->where('owner_id', $targetId)->sum('size');
                    abort_if($used + $incoming > $limit * 1024 * 1024, 413);
                }

                $vault->owner_id = $targetId;
                $vault->saveOrFail();
                $objects->update(['owner_id' => $targetId]);
                $vault->members()->where('user_id', $offer->source_id)->delete();
                $offer->accepted_at = now();
                $offer->saveOrFail();
                AuditLog::record('vault.ownership.transferred', $vault, ['source_id' => $offer->source_id]);
            })));

        return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
    }

    public function cancel(Request $request, string $offer): JsonResponse
    {
        $sourceId = (int) $this->requireUser($request)->id;
        $candidate = SharedVaultOwnershipOffer::query()->where('source_id', $sourceId)->whereKey($offer)->firstOrFail();

        DB::transaction(function () use ($candidate): void {
            $vault = SharedVault::query()->whereKey($candidate->vault_id)->firstOrFail();
            $vault->store()->lockForUpdate()->firstOrFail();
            $current = SharedVaultOwnershipOffer::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            abort_if($current->accepted_at !== null, 409);
            $current->delete();
            AuditLog::record('vault.ownership.offer_cancelled', $vault, ['target_id' => $candidate->target_id]);
        });

        return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
    }

    private function isEligible(SharedVault $vault, User $target, SharedVaultMember $member): bool
    {
        $module = match ($vault->kind) {
            'folder' => 'files',
            'calendar' => 'calendar',
            default => 'passwords',
        };
        $fingerprint = $target->getRawOriginal('public_key_fingerprint');

        return $member->role === VaultRole::Manager && $member->status === 'active'
            && is_string($fingerprint) && $fingerprint !== '' && $member->recipient_fingerprint === $fingerprint
            && $target->getRawOriginal('x25519_public_key') !== null
            && $target->getRawOriginal('mlkem_public_key') !== null && $target->canModule($module);
    }
}
