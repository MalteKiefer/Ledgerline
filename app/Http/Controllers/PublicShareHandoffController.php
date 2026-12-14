<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\PublicShare;
use App\Models\PublicShareBlobBinding;
use App\Models\PublicShareHandoff;
use App\Models\PublicShareStagedBlob;
use App\Models\SharedFolderBlob;
use App\Models\User;
use App\Support\BlobRegistry;
use App\Support\BlobStore;
use App\Support\BlobWriteLock;
use App\Support\PublicShareBlob;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PublicShareHandoffController extends Controller
{
    private const COPY_BATCH = 5;

    public function index(Request $request): View
    {
        $user = $this->requireUser($request);
        $links = PublicShare::query()->where('user_id', $user->id)->orderByDesc('id')->paginate(30);
        $offers = PublicShareHandoff::query()->where('recipient_id', $user->id)
            ->whereNull('completed_at')->where('expires_at', '>', now())->orderBy('expires_at')->paginate(30, ['*'], 'offers');
        $sent = PublicShareHandoff::query()->where('owner_id', $user->id)
            ->whereNull('completed_at')->where('expires_at', '>', now())->orderBy('expires_at')->paginate(30, ['*'], 'sent');
        $senders = User::query()->whereKey($offers->getCollection()->pluck('owner_id')->all())->pluck('email', 'id');

        return view('profile.public-link-transfers', compact('links', 'offers', 'sent', 'senders'));
    }

    public function offer(Request $request, string $token): JsonResponse
    {
        $user = $this->requireUser($request);
        $request->validate(['recipient' => ['required', 'email', 'max:255']]);
        PublicShare::query()->where('token', $token)->where('user_id', $user->id)->firstOrFail(['id']);
        $recipient = User::query()->where('email', $request->string('recipient')->lower()->value())
            ->whereNotNull('email_verified_at')->whereKeyNot($user->id)->first();
        abort_if($recipient === null, 422, __('account.public_link_recipient_unavailable'));

        $offer = DB::transaction(function () use ($token, $user, $recipient): PublicShareHandoff {
            $share = PublicShare::query()->where('token', $token)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            $module = PublicShareBlob::module($share);
            abort_unless($user->canModule($module) && $recipient->canModule($module), 403);
            $prior = PublicShareHandoff::query()->where('public_share_id', $share->getKey())->lockForUpdate()->first();
            abort_if($prior !== null && $prior->completed_at === null && $prior->expires_at->isFuture(), 409);
            abort_if($prior !== null && PublicShareStagedBlob::query()->where('handoff_id', $prior->id)->exists(), 409);
            $prior?->delete();

            return PublicShareHandoff::create([
                'id' => (string) Str::uuid(), 'public_share_id' => $share->getKey(), 'owner_id' => $user->id,
                'recipient_id' => $recipient->id, 'share_version' => $share->version, 'expires_at' => now()->addHour(),
            ]);
        });

        return $this->reply(['state' => 'offered', 'id' => $offer->id], 201);
    }

    public function accept(Request $request, string $id): JsonResponse
    {
        $user = $this->requireUser($request);
        $offer = $this->recipientOffer($id, $user);
        $share = PublicShare::query()->findOrFail($offer->public_share_id);
        $module = PublicShareBlob::module($share);
        BlobWriteLock::run($module, $user->id, function () use ($user, $id, $module): void {
            DB::transaction(function () use ($user, $id, $module): void {
                [$offer, $share, $recipient] = $this->lock($id, $user, $module);
                if ($offer->accepted_at !== null) {
                    return;
                }
                abort_if(PublicShareHandoff::query()->where('recipient_id', $recipient->id)
                    ->whereKeyNot($offer->id)->whereNotNull('accepted_at')->whereNull('completed_at')
                    ->where('expires_at', '>', now())->exists(), 409);

                $refs = $share->blob_refs;
                $bindings = PublicShareBlobBinding::query()->where('public_share_id', $offer->public_share_id)
                    ->get(['blob', 'ref'])->mapWithKeys(static fn (PublicShareBlobBinding $binding): array => [$binding->ref => $binding->blob])->all();
                $refs = array_combine($refs, array_map(static fn (string $ref): string => $bindings[$ref] ?? $ref, $refs));
                $ledger = BlobRegistry::model($module);
                $sizes = $ledger::query()->where('user_id', $offer->owner_id)
                    ->whereIn('blob', array_values($refs))->pluck('size', 'blob');
                $total = 0;
                $rows = [];
                foreach ($refs as $ref => $source) {
                    $storedSize = $sizes->get($source);
                    abort_unless(Str::isUuid($ref) && Str::isUuid($source) && is_numeric($storedSize), 409);
                    $size = (int) $storedSize;
                    abort_if($size < 1, 409);
                    $total += $size;
                    $rows[] = [
                        'handoff_id' => $offer->id, 'module' => $module,
                        'ref' => $ref, 'blob' => (string) Str::uuid(), 'source_blob' => $source, 'size' => $size, 'copied' => false,
                    ];
                }
                $this->checkQuota($recipient, $module, $total);
                foreach (array_chunk($rows, 90) as $chunk) {
                    PublicShareStagedBlob::query()->insert($chunk);
                }
                $offer->forceFill(['accepted_at' => now()])->saveOrFail();
            });
        });

        return $this->reply(['state' => 'accepted']);
    }

    public function advance(Request $request, string $id): JsonResponse
    {
        $user = $this->requireUser($request);
        $offer = $this->recipientOffer($id, $user);
        $share = PublicShare::query()->findOrFail($offer->public_share_id);
        $module = PublicShareBlob::module($share);
        $publish = function () use ($user, $id, $module): array {
            return DB::transaction(function () use ($user, $id, $module): array {
                [$offer, $share, $recipient] = $this->lock($id, $user, $module);
                if ($offer->completed_at !== null) {
                    return ['state' => 'completed', 'remaining' => 0];
                }
                abort_if($offer->accepted_at === null, 409);
                $bindings = PublicShareStagedBlob::query()->where('handoff_id', $offer->id);
                $this->checkQuota($recipient, $module, (int) (clone $bindings)->sum('size'));
                $pending = (clone $bindings)->where('copied', false);
                $disk = BlobStore::disk();
                $prefix = BlobRegistry::prefix($module).'/';
                $ledger = BlobRegistry::model($module);
                foreach ((clone $pending)->orderBy('id')->limit(self::COPY_BATCH)->get() as $binding) {
                    $source = $binding->source_blob;
                    abort_unless(Str::isUuid($source)
                        && $ledger::query()->where('user_id', $offer->owner_id)->where('blob', $source)->exists(), 409);
                    $target = $prefix.$binding->blob;
                    abort_unless($disk->exists($prefix.$source)
                        && $disk->copy($prefix.$source, $target) && $disk->size($target) === $binding->size, 503);
                    $binding->forceFill(['copied' => true])->saveOrFail();
                }

                $remaining = $pending->count();
                if ($remaining !== 0) {
                    return ['state' => 'copying', 'remaining' => $remaining];
                }

                $originals = $ledger::query()->where('user_id', $offer->owner_id)
                    ->whereIn('blob', (clone $bindings)->select('source_blob'))->count();
                abort_if($originals !== $bindings->count(), 409);
                $published = PublicShareBlobBinding::query()->where('public_share_id', $offer->public_share_id);
                $published->delete();
                $bindings->chunkById(100, function ($chunk) use ($ledger, $recipient, $offer): void {
                    $rows = [];
                    $aliases = [];
                    foreach ($chunk as $binding) {
                        $rows[] = ['blob' => $binding->blob, 'user_id' => $recipient->id, 'size' => $binding->size, 'created_at' => now()];
                        $aliases[] = [
                            'public_share_id' => $offer->public_share_id, 'module' => $binding->module,
                            'ref' => $binding->ref, 'blob' => $binding->blob,
                        ];
                    }
                    $ledger::query()->insert($rows);
                    PublicShareBlobBinding::query()->insert($aliases);
                });
                $share->forceFill(['user_id' => $recipient->id, 'version' => $share->version + 1])->saveOrFail();
                $bindings->delete();
                $offer->forceFill(['completed_at' => now(), 'expires_at' => now()->addDay()])->saveOrFail();

                return ['state' => 'completed', 'remaining' => 0];
            });
        };
        // A source object can be revoked while the handoff is waiting for the
        // next batch. Lock both ledgers and recheck all references on publish.
        $first = min($offer->owner_id, $user->id);
        $second = max($offer->owner_id, $user->id);
        $state = BlobWriteLock::run($module, $first, fn (): array => BlobWriteLock::run($module, $second, $publish));

        return $this->reply($state);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $user = $this->requireUser($request);
        $owned = fn () => PublicShareHandoff::query()->whereKey($id)->where(fn ($query) => $query
            ->where('owner_id', $user->id)->orWhere('recipient_id', $user->id));
        DB::transaction(function () use ($owned): void {
            $candidate = $owned()->firstOrFail();
            PublicShare::query()->whereKey($candidate->public_share_id)->lockForUpdate()->firstOrFail();
            $offer = $owned()->lockForUpdate()->firstOrFail();
            abort_if($offer->completed_at !== null, 409);
            $offer->forceFill(['expires_at' => now()->subSecond()])->saveOrFail();
        });

        return $this->reply(['state' => 'cancelled']);
    }

    private function recipientOffer(string $id, User $recipient): PublicShareHandoff
    {
        return PublicShareHandoff::query()->whereKey($id)->where('recipient_id', $recipient->id)->firstOrFail();
    }

    /** @return array{PublicShareHandoff, PublicShare, User} */
    private function lock(string $id, User $recipient, string $module): array
    {
        $candidate = $this->recipientOffer($id, $recipient);
        $users = User::query()->whereKey([$candidate->owner_id, $recipient->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $owner = $users->get($candidate->owner_id);
        $recipient = $users->get($recipient->id);
        abort_unless($owner !== null && $recipient !== null && $owner->canModule($module) && $recipient->canModule($module)
            && $owner->getAttribute('purge_started_at') === null && $recipient->getAttribute('purge_started_at') === null, 403);
        $share = PublicShare::query()->whereKey($candidate->public_share_id)->lockForUpdate()->firstOrFail();
        $offer = PublicShareHandoff::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        if ($offer->completed_at !== null) {
            abort_if($offer->expires_at->isPast() || $share->user_id !== $offer->recipient_id, 409);

            return [$offer, $share, $recipient];
        }
        abort_if($offer->expires_at->isPast() || $share->user_id !== $offer->owner_id
            || $share->version !== $offer->share_version || PublicShareBlob::module($share) !== $module, 409);

        return [$offer, $share, $recipient];
    }

    private function checkQuota(User $recipient, string $module, int $size): void
    {
        $files = $module === 'files';
        $limit = ($files ? $recipient->effectiveFilesQuotaMb() : $recipient->effectiveGalleryQuotaMb()) * 1048576;
        if ($limit > 0) {
            $ledger = BlobRegistry::model($module);
            $used = (int) $ledger::query()->where('user_id', $recipient->id)->sum('size');
            if ($files) {
                $used += (int) SharedFolderBlob::query()->where('owner_id', $recipient->id)->sum('size');
            }
            abort_if($used + $size > $limit, 413);
        }
    }

    /** @param array<string, mixed> $data */
    private function reply(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
