<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\GalleryStore;
use App\Models\User;
use App\Support\BlobAudit;
use App\Support\BlobStore;
use App\Support\BlobWriteLock;
use App\Support\SealedStream;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shared zero-knowledge blob store. The files and gallery modules both keep the
 * whole structure/metadata sealed inside their opaque index and expose only the
 * OPAQUE CONTENT BLOBS here: ciphertext bytes stored at "{module}/{blob}" plus an
 * ownership ledger ({module}_blobs) for quota + access control. The server cannot
 * read a blob's contents, its metadata, or which index entry references it.
 *
 * Everything below — upload (whole + S3 multipart), quota, per-user write lock,
 * reconcile, orphan-safe raw stream and owner-scoped delete — is identical across
 * the two modules; a concrete subclass only supplies its ledger model and module
 * name (and, for the gallery, the hour-snapped created_at stamp).
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 */
abstract class BlobStoreController extends Controller
{
    /**
     * Fully-qualified ownership-ledger model (FileBlob / GalleryBlob).
     *
     * @return class-string<TModel>
     */
    abstract protected function blobModel(): string;

    /** Module slug — the disk prefix, config namespace and lock-key stem. */
    abstract protected function module(): string;

    /** Whole-upload body cap (MiB). Gallery caps tighter than files. */
    protected function maxUploadMb(): int
    {
        return $this->configInt($this->module().'.max_upload_mb', 512);
    }

    /**
     * Read a config value as an int, tolerating scalar/numeric-string values
     * (env-sourced config often arrives as a string). Narrows the `mixed` config
     * value before casting; identical result to `(int) config(...)` for scalars,
     * falls back to the default for non-scalar (null/array) values.
     */
    private function configInt(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_scalar($value) ? (int) $value : $default;
    }

    /**
     * Ledger timestamp for a newly stored blob. Files record the real time; the
     * gallery snaps to the hour so the per-photo blob cluster (original/thumb/
     * medium/meta/crops uploaded within seconds) can't be grouped by upload time.
     */
    protected function stampedAt(): Carbon
    {
        return now();
    }

    protected function disk(): Filesystem
    {
        return BlobStore::disk();
    }

    // ---- Ownership strategy hooks ----
    // Subclasses override these to redirect ownership to a shared folder owner
    // instead of the acting caller. For the personal subclasses (FileController /
    // GalleryBlobController / ContactBlobController) the defaults reproduce the
    // current behavior exactly, so no call-site changes are needed there.

    /** Id stamped on new ledger rows and used for quota. Default: the caller. */
    protected function ownerId(Request $request): int
    {
        $user = $this->requireUser($request);

        return (int) $user->id;
    }

    /**
     * Base ledger query the access/usage/reconcile paths are scoped through.
     *
     * @return Builder<TModel>
     */
    protected function scopeLedger(Request $request): Builder
    {
        $user = $this->requireUser($request);
        $model = $this->blobModel();

        /** @var Builder<TModel> $query */
        $query = $model::query();

        return $query->where('user_id', (int) $user->id);
    }

    /**
     * Columns (besides blob/size/created_at) written when registering a blob.
     *
     * @return array<string, mixed>
     */
    protected function stampAttributes(Request $request): array
    {
        $user = $this->requireUser($request);

        return ['user_id' => (int) $user->id];
    }

    /** Owner id recorded in a chunk session's ledger row. Default: the caller. */
    protected function chunkOwnerId(Request $request): int
    {
        $user = $this->requireUser($request);

        return (int) $user->id;
    }

    /** Hook for subclasses that need extra authorization on raw reads (default: none). */
    protected function authorizeRaw(Request $request, string $blob): void {}

    /** Hook for subclasses that need extra authorization on mutations (default: none). */
    protected function authorizeMutation(Request $request): void {}

    /**
     * Re-authorize a chunked-upload continuation (part/complete). The 12h upload
     * session outlives a membership change, so a shared scope MUST re-check its policy
     * on every part/complete — otherwise a member revoked (rotate-on-removal) after
     * chunkInit could still finish the upload and write a blob attributed to the owner's
     * quota. Defaults to the same gate as any mutation.
     */
    protected function authorizeChunk(Request $request): void
    {
        $this->authorizeMutation($request);
    }

    /**
     * Authorize the DESTRUCTIVE reconcile (blob prune) specifically. Defaults to the
     * same gate as any mutation; a shared scope raises it (e.g. manage-only) so a
     * lesser role cannot prune a ledger it doesn't own.
     */
    protected function authorizeReconcile(Request $request): void
    {
        $this->authorizeMutation($request);
    }

    /**
     * Lock id used to serialize concurrent reconcile calls. The default uses
     * the acting user id, preserving personal-blob behavior exactly. Subclasses
     * that attribute blobs to a shared owner (e.g. a vault owner) override this
     * to return the owner id so all members of the same shared scope share the
     * same lock key and concurrent reconciles are serialized correctly.
     */
    protected function reconcileLockId(Request $request): int
    {
        $user = $this->requireUser($request);

        return (int) $user->id;
    }

    /**
     * Extra key→value pairs to merge into the chunk session cache when a
     * multipart upload is initialised. Subclasses use this to thread context
     * (e.g. vault_id) that is needed at completion time without re-authorising
     * a route-bound model from the stale cached session.
     *
     * @return array<string, mixed>
     */
    protected function chunkSessionExtra(Request $request): array
    {
        return [];
    }

    /**
     * Ledger columns (besides blob/size/created_at) written when a multipart
     * upload completes. The default stamps `user_id` from `$session['owner']`,
     * preserving the existing personal-blob behavior exactly.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    protected function chunkLedgerAttributes(array $session): array
    {
        return ['user_id' => $session['owner']];
    }

    // ---- End ownership strategy hooks ----

    /** Current storage usage for the user (live blob bytes vs quota). */
    public function usage(Request $request): JsonResponse
    {
        return response()->json(['used' => $this->usedBytesFor($request), 'quota' => $this->quotaBytes($this->ownerId($request))])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    /** Bytes occupied by the ledger scope for this request (live blob bytes vs quota). */
    protected function usedBytesFor(Request $request): int
    {
        return (int) $this->scopeLedger($request)->sum('size');
    }

    /**
     * Reclaim blobs the sealed index no longer references. The server can't see
     * the (sealed) reference graph, so the client sends the set of blob ids its
     * index still points at; any of the caller's OWN blobs not in that set — and
     * older than the grace window, so an in-flight upload not yet saved into the
     * index is never reaped — are freed. This is how removed content releases its
     * quota under zero-knowledge.
     */
    public function reconcile(Request $request): JsonResponse
    {
        // Reconcile is DESTRUCTIVE (it frees blobs). Its authorization is separate
        // from a plain upload/delete: a shared folder requires MANAGE here (not just
        // editor) so a single editor cannot prune the owner's whole ledger.
        $this->authorizeReconcile($request);

        $request->validate([
            'version' => [$this->module() === 'gallery' ? 'required' : 'sometimes', 'integer', 'min:0'],
            'blobs' => ['present', 'array', 'list', 'max:100000'],
            // Explicit acknowledgement that an EMPTY live-set (prune everything) is
            // intended. A client with a degraded/failed index must never send this;
            // the guard below refuses an empty-set prune of a non-empty ledger without it.
            'allow_empty' => ['sometimes', 'boolean'],
        ]);

        $lockId = $this->reconcileLockId($request);
        // Avoid expanding 100,000 wildcard rules before the list limit is checked.
        $live = [];
        foreach ($request->collect('blobs') as $id) {
            abort_unless(is_string($id) && Str::isUuid($id), 422);
            $live[$id] = true;
        }

        // Floor guard against a catastrophic wipe: if the caller's live-set is EMPTY
        // but its ledger still holds blobs, that is almost always a bug (a failed/
        // degraded index that produced no refs), and reconciling would delete the
        // whole library after the grace window. Refuse unless the client explicitly
        // confirms an intentional full prune with allow_empty.
        if ($live === [] && ! $request->boolean('allow_empty') && $this->scopeLedger($request)->exists()) {
            BlobAudit::record('reconcile_refused', $this->module(), [
                'user_id' => $this->reconcileLockId($request),
                'result' => 'refused',
                'reason' => 'empty_live_set',
            ]);

            return response()->json(['error' => 'empty_live_set', 'message' => 'refusing to prune a non-empty ledger with an empty live-set'], 422);
        }

        $grace = Carbon::now()->subHours($this->configInt($this->module().'.blob_orphan_grace_hours', 24));
        $disk = $this->disk();
        $prefix = $this->module();

        // Serialize against the ledger scope's lock so concurrent reconciles from
        // different members of the same shared scope don't race against each other.
        $this->withUserLock($lockId, function () use ($request, $live, $grace, $disk, $prefix, $lockId): void {
            abort_unless($this->reconcileLockId($request) === $lockId, 409);
            if ($prefix === 'gallery') {
                $version = GalleryStore::query()->whereKey($lockId)->first(['version'])?->version ?? 0;
                abort_if((int) $version !== $request->integer('version'), 409, 'Gallery index changed');
            }
            $this->reclaimableLedger($request)
                ->where('created_at', '<', $grace)
                ->orderBy('blob')
                ->chunkById(500, function (Collection $rows) use ($live, $disk, $prefix, $lockId): void {
                    foreach ($rows as $row) {
                        // The blob id is the row's primary key ($primaryKey = 'blob'),
                        // a UUID string; narrow the mixed key before use as a string.
                        $key = $row->getKey();
                        $blob = is_scalar($key) ? (string) $key : '';
                        if ($blob === '' || isset($live[$blob])) {
                            continue;
                        }
                        $size = $row->getAttribute('size');
                        abort_unless($row->delete() === true, 503);
                        // Commit ledger changes first. An interrupted unlink is
                        // recoverable by the orphan sweep. A rolled back deletion
                        // must never leave a ledger pointing at a missing object.
                        $unlink = static function () use ($disk, $prefix, $blob): void {
                            abort_unless($disk->delete($prefix.'/'.$blob), 503);
                        };
                        if (DB::transactionLevel() > 0) {
                            DB::afterCommit($unlink);
                        } else {
                            $unlink();
                        }
                        // Forensic trail: a reconcile freed this grace-expired,
                        // no-longer-referenced blob. This is the path that reclaimed
                        // the missing shard in the incident — every deletion is logged
                        // with the actor so it is always attributable.
                        BlobAudit::record('reconcile_delete', $prefix, [
                            'blob' => $blob,
                            'size' => is_numeric($size) ? (int) $size : null,
                            'user_id' => $lockId,
                            'reason' => 'reconcile',
                        ]);
                    }
                }, 'blob');
        });

        return response()->json(['used' => $this->usedBytesFor($request), 'quota' => $this->quotaBytes($this->ownerId($request))]);
    }

    /** Store one uploaded (already encrypted) blob and return its id. */
    public function upload(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:'.($this->maxUploadMb() * 1024)],
        ]);

        $uid = $this->ownerId($request);
        // Reject early, then recheck under the same lock as multipart completion.
        $incoming = (int) $request->file('file')->getSize();
        abort_if($this->quotaExceeded($uid, $incoming), 413, __('files.quota_exceeded'));

        $file = $request->file('file');
        abort_unless(in_array($file->getClientOriginalName(), ['blob.enc', 'shard.enc', 'blob'], true)
            && SealedStream::valid($file), 422);

        $id = (string) Str::uuid();
        $prefix = $this->module();
        // Fail loudly on a failed/short storage write instead of recording a
        // valid-looking blob id whose bytes are missing.
        abort_if($this->disk()->putFileAs($prefix, $request->file('file'), $id) === false, 500, __('files.upload_failed'));
        abort_unless($this->disk()->exists($prefix.'/'.$id), 500, __('files.upload_failed'));
        // Record the uploader + stored byte size: this is the permanent blob
        // ownership ledger (quota + access control + orphan reclaim).
        $model = $this->blobModel();
        $size = (int) $request->file('file')->getSize();
        $this->withUserLock($uid, function () use ($model, $request, $id, $size, $uid, $prefix): void {
            abort_unless($this->ownerId($request) === $uid, 409);
            if ($this->quotaExceeded($uid, $size)) {
                $this->disk()->delete($prefix.'/'.$id);
                abort(413, __('files.quota_exceeded'));
            }
            $model::create(array_merge($this->stampAttributes($request), [
                'blob' => $id,
                'size' => $size,
                'created_at' => $this->stampedAt(),
            ]));
        });

        BlobAudit::record('create', $this->module(), [
            'blob' => $id,
            'size' => $size,
            'sha256' => BlobAudit::hashSmallFile((string) $request->file('file')->getRealPath(), $size),
            'user_id' => $uid,
            'reason' => 'upload',
        ]);

        return response()->json(['id' => $id], 201);
    }

    // ---- Chunked (S3 multipart) upload for large files ----
    // Each chunk is a small request, so it sidesteps the nginx/PHP body-size
    // limits, and the parts stream straight to object storage — GB files work.

    /** Part size the client should slice with (S3 requires >= 5 MiB per part). */
    protected const CHUNK_PART_SIZE = 8 * 1024 * 1024;

    /** Begin a multipart upload; returns an opaque session token + the blob id. */
    public function chunkInit(Request $request): JsonResponse
    {
        $this->authorizeChunk($request);
        $request->validate([
            // max_upload_mb bounds a single POST body — irrelevant here since the
            // file arrives in small parts. Bound by the S3 multipart ceiling
            // instead (10 000 parts) so multi-GB uploads are allowed.
            'size' => ['required', 'integer', 'min:48', 'max:'.(10000 * self::CHUNK_PART_SIZE)],
            'name' => ['sometimes', 'in:blob.enc'],
        ]);
        $user = $this->requireUser($request);
        $size = $request->integer('size');
        $owner = $this->chunkOwnerId($request);
        $extra = $this->chunkSessionExtra($request);
        abort_unless(SealedStream::isPaddedSize($size), 422);
        abort_if($this->quotaExceeded($owner, $size), 413, __('files.quota_exceeded'));

        $id = (string) Str::uuid();
        $disk = $this->disk();
        abort_unless($disk instanceof AwsS3V3Adapter, 500);
        $key = $disk->path($this->module().'/'.$id);
        $res = $this->s3()->createMultipartUpload(['Bucket' => $this->bucket(), 'Key' => $key]);

        $uploadId = $res['UploadId'] ?? null;
        abort_unless(is_string($uploadId) && $uploadId !== '', 502, __('files.upload_failed'));

        $token = (string) Str::uuid();
        $stored = Cache::put($this->chunkKey($token), array_merge([
            'uploadId' => $uploadId, 'key' => $key, 'id' => $id,
            'actor' => (int) $user->id,
            'owner' => $owner, 'size' => $size,
        ], $extra), now()->addHours(12));
        if (! $stored) {
            $this->s3()->abortMultipartUpload(['Bucket' => $this->bucket(), 'Key' => $key, 'UploadId' => $uploadId]);
            abort(503, __('files.upload_failed'));
        }

        return response()->json(['token' => $token, 'id' => $id, 'partSize' => self::CHUNK_PART_SIZE]);
    }

    /** Upload one part; returns its ETag for the completion call. */
    public function chunkPart(Request $request): JsonResponse
    {
        $this->authorizeChunk($request);
        $request->validate([
            'token' => ['required', 'uuid'],
            'part' => ['required', 'integer', 'min:1', 'max:10000'],
            'chunk' => ['required', 'file', 'max:'.(self::CHUNK_PART_SIZE / 1024)],
        ]);
        $s = $this->chunkSession($request);
        $part = $request->integer('part');
        $chunk = $request->file('chunk');
        abort_if(isset($s['finished']), 404);
        $remaining = $s['size'] - ($part - 1) * self::CHUNK_PART_SIZE;
        abort_unless($remaining > 0 && $chunk->getSize() === min($remaining, self::CHUNK_PART_SIZE)
            && $chunk->getClientOriginalName() === 'chunk'
            && ($part !== 1 || SealedStream::valid($chunk, $s['size'] > self::CHUNK_PART_SIZE)), 422);
        $body = fopen($chunk->getRealPath(), 'rb');
        abort_if($body === false, 500, __('files.upload_failed'));
        try {
            $res = $this->s3()->uploadPart([
                'Bucket' => $this->bucket(), 'Key' => $s['key'], 'UploadId' => $s['uploadId'],
                'PartNumber' => $part,
                'Body' => $body,
            ]);
        } finally {
            if (is_resource($body)) {
                fclose($body);
            }
        }

        return response()->json(['part' => $part, 'etag' => $res['ETag']]);
    }

    /** Finish the upload and register the blob (same contract as upload()). */
    public function chunkComplete(Request $request): JsonResponse
    {
        $this->authorizeChunk($request);
        $request->validate([
            'token' => ['required', 'uuid'],
            'parts' => ['required', 'array', 'min:1', 'max:10000'],
            'parts.*.part' => ['required', 'integer', 'min:1'],
            'parts.*.etag' => ['required', 'string', 'max:256'],
        ]);
        $owner = $this->chunkOwnerId($request);

        return $this->withUserLock($owner, function () use ($request, $owner): JsonResponse {
            abort_unless($this->chunkOwnerId($request) === $owner, 409);
            $s = $this->chunkSession($request);
            $cacheKey = $this->chunkKey($request->string('token')->toString());
            /** @var array<int, array{part: int|string, etag: string}> $input */
            $input = $request->input('parts');
            $parts = collect($input)
                ->map(fn (array $p): array => ['PartNumber' => (int) $p['part'], 'ETag' => $p['etag']])
                ->sortBy('PartNumber')->all();
            $parts = array_values($parts);
            $expected = (int) ceil($s['size'] / self::CHUNK_PART_SIZE);
            abort_unless(array_column($parts, 'PartNumber') === range(1, $expected), 422);
            $digest = hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
            if (isset($s['finished'])) {
                abort_unless($s['finished'] === $digest, 409);

                return response()->json(['id' => $s['id']], 201);
            }
            abort_if($this->quotaExceeded($owner, $s['size']), 413, __('files.quota_exceeded'));

            $object = ['Bucket' => $this->bucket(), 'Key' => $s['key']];
            try {
                $this->s3()->completeMultipartUpload($object + [
                    'UploadId' => $s['uploadId'], 'MultipartUpload' => ['Parts' => $parts],
                ]);
            } catch (S3Exception $e) {
                if (in_array($e->getAwsErrorCode(), ['InvalidPart', 'InvalidPartOrder', 'EntityTooSmall'], true)) {
                    abort(422);
                }
                // Retry a lost completion response only for the exact object
                // created by this server-issued session. HEAD verifies its size.
                if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                    throw $e;
                }
            }
            $length = $this->s3()->headObject($object)['ContentLength'] ?? null;
            if (! is_numeric($length) || (int) $length !== $s['size']) {
                $this->s3()->deleteObject($object);
                Cache::forget($cacheKey);
                abort(502, __('files.upload_failed'));
            }
            $model = $this->blobModel();
            $model::firstOrCreate(
                ['blob' => $s['id']],
                array_merge($this->chunkLedgerAttributes($s), ['size' => $s['size'], 'created_at' => $this->stampedAt()]),
            );
            // Keep a short receipt for retries, never the chunk bytes.
            Cache::put($cacheKey, $s + ['finished' => $digest], now()->addMinutes(15));
            BlobAudit::record('create', $this->module(), [
                'blob' => $s['id'], 'size' => $s['size'], 'user_id' => $owner, 'reason' => 'upload_chunked',
            ]);

            return response()->json(['id' => $s['id']], 201);
        });
    }

    /** Aborting an expired or completed session never removes a committed object. */
    public function chunkAbort(Request $request): JsonResponse
    {
        $this->authorizeChunk($request);
        $request->validate(['token' => ['required', 'uuid']]);

        return $this->withUserLock($this->chunkOwnerId($request), function () use ($request): JsonResponse {
            $key = $this->chunkKey($request->string('token')->toString());
            if (Cache::has($key)) {
                $s = $this->chunkSession($request);
                if (! isset($s['finished'])) {
                    try {
                        $this->s3()->abortMultipartUpload(['Bucket' => $this->bucket(), 'Key' => $s['key'], 'UploadId' => $s['uploadId']]);
                    } catch (S3Exception $e) {
                        if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                            throw $e;
                        }
                    }
                    Cache::forget($key);
                }
            }

            return response()->json(['ok' => true]);
        });
    }

    private function s3(): S3Client
    {
        // The blob disk is always an S3-compatible adapter (files/gallery/shared
        // folders all use S3/B2); narrow so the multipart client is well-typed.
        $disk = $this->disk();
        abort_unless($disk instanceof AwsS3V3Adapter, 500);

        return $disk->getClient();
    }

    private function bucket(): string
    {
        $disk = config('files.disk');
        $diskName = is_scalar($disk) ? (string) $disk : '';
        $bucket = config('filesystems.disks.'.$diskName.'.bucket');

        return is_scalar($bucket) ? (string) $bucket : '';
    }

    private function chunkKey(string $token): string
    {
        return 'chunk-upload:'.$this->module().':'.$token;
    }

    /**
     * Load + authorise a chunk session (must belong to the acting user).
     *
     * @return array{key: string, uploadId: string, id: string, size: int, ...<string, mixed>}
     */
    private function chunkSession(Request $request): array
    {
        $user = $this->requireUser($request);
        $s = Cache::get($this->chunkKey($request->string('token')->toString()));
        abort_unless(is_array($s), 404);
        $actor = $s['actor'] ?? 0;
        abort_if(! is_scalar($actor) || (int) $actor !== (int) $user->id, 404);

        // The session was stored (chunkInit) as a string-keyed array; re-key on the
        // string cast so the mixed-keyed cache read matches the declared shape
        // without an inline type override. Values are preserved verbatim.
        $session = [];
        foreach ($s as $k => $v) {
            $session[(string) $k] = $v;
        }

        abort_unless(is_string($session['key'] ?? null) && is_string($session['uploadId'] ?? null)
            && is_string($session['id'] ?? null) && is_int($session['size'] ?? null)
            && ($session['owner'] ?? null) === $this->chunkOwnerId($request), 404);
        foreach ($this->chunkSessionExtra($request) as $key => $value) {
            abort_unless(($session[$key] ?? null) === $value, 404);
        }

        return $session;
    }

    /** Bytes the user currently occupies (every blob in their ledger). */
    protected function usedBytes(int $userId): int
    {
        $model = $this->blobModel();

        return (int) $model::where('user_id', $userId)->sum('size');
    }

    /**
     * Quota in bytes (0 = unlimited). A per-user override on the users table
     * ({module}_quota_mb, admin-set) takes precedence over the workspace default;
     * only the personal files/gallery modules carry a per-user column.
     */
    protected function quotaBytes(?int $userId = null): int
    {
        $module = $this->module();
        if ($userId !== null && in_array($module, ['files', 'gallery'], true)) {
            $override = User::whereKey($userId)->value($module.'_quota_mb');
            if (is_numeric($override) && (int) $override > 0) {
                return (int) $override * 1024 * 1024;
            }
        }

        return $this->configInt($module.'.quota_mb', 0) * 1024 * 1024;
    }

    private function quotaExceeded(int $userId, int $incoming): bool
    {
        $quota = $this->quotaBytes($userId);

        return $quota > 0 && ($this->usedBytes($userId) + $incoming) > $quota;
    }

    /**
     * Serialize a user's storage-mutating operation so concurrent uploads and a
     * reconcile can't each read a stale ledger baseline and collectively
     * overshoot the quota or reap a just-referenced blob.
     *
     * @template T
     *
     * @param  \Closure(): T  $fn
     * @return T
     */
    private function withUserLock(int $userId, \Closure $fn)
    {
        $scope = $this->module() === 'shared-folders' ? 'files' : $this->module();

        return BlobWriteLock::run($scope, $userId, $fn);
    }

    /** Stream a stored blob's ciphertext back to the browser (owner only). */
    public function raw(Request $request, string $blob): StreamedResponse
    {
        // Use the named route parameter directly so subclasses whose routes have
        // extra segments (e.g. {vault}/{blob}) don't receive the wrong value when
        // Laravel's positional dependency resolver maps the first string route
        // parameter to $blob instead of the one actually named "blob".
        $blob = (string) ($request->route('blob') ?? $blob);
        abort_unless(Str::isUuid($blob), 404);
        $this->authorizeRaw($request, $blob);
        // Only serve bytes the caller is authorized to see in the blob ledger —
        // otherwise any authenticated user could fetch any blob by guessing its UUID.
        abort_unless((clone $this->scopeLedger($request))->where('blob', $blob)->exists(), 404);
        $path = $this->module().'/'.$blob;
        abort_unless($this->disk()->exists($path), 404);

        // The bytes are ciphertext, but force download + a script-less sandbox as
        // defense in depth (the client decrypts in memory; nothing renders here).
        //
        // Blobs are content-addressed: a UUID's bytes never change (a new version
        // is a new blob; deletion 404s). So the ciphertext is safe to cache hard
        // in the browser — this is what lets a second gallery/files visit skip
        // re-downloading every thumbnail. `private` keeps it out of shared proxies;
        // the bytes are ciphertext regardless, so a local disk cache stays ZK-safe.
        return BlobStore::immutableResponse(
            $this->disk()->response($path, 'file', ['Content-Type' => 'application/octet-stream'], 'attachment'),
            $blob,
        );
    }

    /**
     * Batch raw fetch (Store v3 §10.4/A4): stream many owned ciphertext blobs in a
     * single response so a cold shard/thumbnail load at 18k needs one round-trip
     * instead of hundreds. Owner-scoped exactly like raw() — only blobs present in
     * the caller's ledger are emitted; unknown/foreign/missing ids are silently
     * skipped (404-hiding, the client tolerates gaps and falls back to raw()).
     *
     * Wire format (self-describing, streamable): for each returned blob, in request
     * order, a frame `[u32le idLen][id utf8][u32le dataLen][ciphertext]`. The bytes
     * are the same framed secretstream ciphertext raw() serves. Never any plaintext.
     */
    public function rawBatch(Request $request): StreamedResponse
    {
        $request->validate([
            'blobs' => ['required', 'array', 'max:512'],
            'blobs.*' => ['required', 'string', 'uuid'],
        ]);

        $requested = array_values(array_unique(
            $request->collect('blobs')->map(static fn ($b): string => is_scalar($b) ? (string) $b : '')->all()
        ));
        $sizes = (clone $this->scopeLedger($request))->whereIn('blob', $requested)->pluck('size', 'blob');
        $disk = $this->disk();
        $prefix = $this->module();

        return response()->stream(function () use ($requested, $sizes, $disk, $prefix): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            $remaining = 32 * 1024 * 1024;
            $deadline = hrtime(true) + 20_000_000_000;
            try {
                foreach ($requested as $blob) {
                    if (connection_aborted() || hrtime(true) >= $deadline) {
                        break;
                    }
                    $size = $sizes->get($blob);
                    if (! is_numeric($size) || (int) $size < 1 || (int) $size > self::CHUNK_PART_SIZE) {
                        continue; // Missing, foreign, legacy without a known size or too large for batch.
                    }
                    $size = (int) $size;
                    $header = pack('V', strlen($blob)).$blob.pack('V', $size);
                    if ($size + strlen($header) > $remaining) {
                        continue;
                    }
                    // Stage one bounded ciphertext frame. A missing or truncated
                    // object cannot result in a broken length prefix on the wire.
                    $contents = $this->readBatchObject($disk, $prefix.'/'.$blob, $size, $deadline);
                    if ($contents === null) {
                        continue;
                    }
                    fwrite($out, $header);
                    fwrite($out, $contents);
                    $remaining -= $size + strlen($header);
                    flush();
                }
            } finally {
                fclose($out);
            }
        }, 200, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function readBatchObject(Filesystem $disk, string $path, int $size, int|float $deadline): ?string
    {
        $stream = null;
        try {
            if ($disk instanceof AwsS3V3Adapter) {
                $timeout = ($deadline - hrtime(true)) / 1_000_000_000;
                if ($timeout <= 0) {
                    return null;
                }
                // One bounded GET instead of HEAD/GET/HEAD. The extra byte
                // detects an object larger than the ownership ledger specifies.
                $body = $disk->getClient()->getObject([
                    'Bucket' => $this->bucket(),
                    'Key' => $disk->path($path),
                    'Range' => 'bytes=0-'.$size,
                    '@http' => ['timeout' => $timeout, 'connect_timeout' => min(3, $timeout)],
                    '@retries' => 0,
                ])['Body'];
                $stream = $body instanceof StreamInterface ? $body->detach() : null;
            } else {
                $stream = $disk->readStream($path);
            }
            if (! is_resource($stream)) {
                return null;
            }
            $contents = stream_get_contents($stream, $size + 1);

            return is_string($contents) && strlen($contents) === $size ? $contents : null;
        } catch (\Throwable) {
            // Omitted IDs use the existing individually retriable GET path.
            return null;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Delete an owned blob's bytes + ledger row. The client calls this when its
     * sealed index stops referencing the blob (permanent delete, version-cap
     * overflow, rendition swap). Owner-scoped; unknown blob = already gone
     * (idempotent).
     */
    public function deleteBlob(Request $request, string $blob): JsonResponse
    {
        // Use the named route parameter for the same reason as raw() above.
        $blob = (string) ($request->route('blob') ?? $blob);
        abort_unless(Str::isUuid($blob), 404);
        $this->authorizeMutation($request);

        // Owner-scope the lookup and always answer identically (idempotent), so a
        // foreign or missing blob is indistinguishable — no 403-vs-200 ownership
        // oracle, mirroring raw()'s uniform-404 pattern.
        $owner = $this->reconcileLockId($request);

        return $this->withUserLock($owner, function () use ($request, $blob, $owner): JsonResponse {
            abort_unless($this->reconcileLockId($request) === $owner, 409);
            $row = $this->reclaimableLedger($request)->where('blob', $blob)->first();
            if ($row === null) {
                $retained = $this->scopeLedger($request)->where('blob', $blob)->exists();

                return response()->json(['deleted' => ! $retained]);
            }
            $size = $row->getAttribute('size');
            abort_unless($row->delete() === true, 503);
            $unlink = fn () => $this->disk()->delete($this->module().'/'.$blob);
            if (DB::transactionLevel() > 0) {
                DB::afterCommit($unlink);
            } else {
                $unlink();
            }
            BlobAudit::record('delete', $this->module(), [
                'blob' => $blob,
                'size' => is_numeric($size) ? (int) $size : null,
                'user_id' => $this->ownerId($request),
                'reason' => 'client_delete',
            ]);

            return response()->json(['deleted' => true]);
        });
    }

    /**
     * @return Builder<TModel>
     */
    private function reclaimableLedger(Request $request): Builder
    {
        $ledger = $this->scopeLedger($request);
        $blob = $ledger->getModel()->qualifyColumn('blob');

        $ledger->whereNotExists(DB::table('transfer_history_blobs')
            ->where('module', $this->module())
            ->whereColumn('blob', $blob));
        if (in_array($this->module(), ['files', 'gallery'], true)) {
            $ledger->whereNotExists(DB::table('public_share_blob_bindings')
                ->where('module', $this->module())
                ->whereColumn('blob', $blob));
        }

        return $ledger;
    }
}
