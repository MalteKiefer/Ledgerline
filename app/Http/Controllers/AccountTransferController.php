<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AccountTransferObject;
use App\Models\AccountTransferRun;
use App\Models\ContactsStore;
use App\Models\FilesStore;
use App\Models\GalleryStore;
use App\Models\InvoicesStore;
use App\Models\MailMessage;
use App\Models\ModuleStore;
use App\Models\NotesStore;
use App\Models\PasswordsStore;
use App\Models\PublicShare;
use App\Models\SharedFolderBlob;
use App\Models\SharedVault;
use App\Models\SharedVaultMember;
use App\Models\StoreHistory;
use App\Models\User;
use App\Models\Vault;
use App\Rules\SealedPayload;
use App\Support\AccountTransferMultipart;
use App\Support\BlobRegistry;
use App\Support\BlobStore;
use App\Support\BlobWriteLock;
use App\Support\Mail\SealedMail;
use App\Support\SealedStream;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Move encrypted roots between vaults. The browser handles all key changes.
 *
 * @phpstan-type ImportHistory array{version: int, ciphertext: string, saved_at: ?string, refs: list<mixed>}
 * @phpstan-type ImportRoot array{store: string, version: int, ciphertext: string, refs: list<mixed>, history: list<ImportHistory>}
 * @phpstan-type ImportRefs array{module: string, ids: list<mixed>}
 * @phpstan-type ImportMail array{id: string, folder: string, saved_at: ?string, trashed: bool, sealed_key: string, dedup: string, envelope: ?string, envelope_key: ?string}
 */
final class AccountTransferController extends Controller
{
    private const MAX_ROOT_BYTES = 16 * 1024 * 1024;

    private const MAX_ARCHIVE_BYTES = 16 * 1024 ** 3;

    private const MAX_STAGE_BYTES = 20 * 1024 ** 3;

    private const MAX_DIRECT_BYTES = 128 * 1024 ** 2;

    private const MAX_MULTIPART_BYTES = 2 * 1024 ** 3;

    private const MAX_ARCHIVE_OBJECTS = 20000;

    private const MAX_OBJECTS = 25000;

    private const MAX_HISTORY_REFERENCES = 500000;

    /** @var array<string, class-string<FilesStore|GalleryStore|NotesStore|InvoicesStore|PasswordsStore|ContactsStore>> */
    private const SHARDED = [
        'contacts' => ContactsStore::class,
        'files' => FilesStore::class,
        'gallery' => GalleryStore::class,
        'invoices' => InvoicesStore::class,
        'notes' => NotesStore::class,
        'passwords' => PasswordsStore::class,
    ];

    public function snapshot(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);
        abort_if($user->getAttribute('purge_started_at') !== null, 409);
        $owner = $user->id;
        $bytes = $this->rootBytes(ModuleStore::query()->where('user_id', $owner))
            + $this->rootBytes(StoreHistory::query()->where('user_id', $owner));
        foreach (self::SHARDED as $model) {
            $bytes += $this->rootBytes($model::query()->where('user_id', $owner));
        }
        abort_if($bytes > self::MAX_ROOT_BYTES, 413, 'The account index exceeds the transfer limit.');
        $moduleRows = ModuleStore::query()->where('user_id', $owner)->get(['module', 'ciphertext', 'version']);
        $roots = [];
        $bytes = 0;
        foreach ($moduleRows as $row) {
            $name = 'store:'.$row->module;
            $this->authorizeStore($user, $name);
            abort_if($row->ciphertext === null, 409, 'An account index is incomplete.');
            $bytes += strlen($row->ciphertext);
            abort_if($bytes > self::MAX_ROOT_BYTES, 413);
            $roots[$name] = ['version' => $row->version, 'ciphertext' => $row->ciphertext];
        }
        foreach (self::SHARDED as $name => $model) {
            $row = $model::query()->where('user_id', $owner)->first();
            if ($row !== null) {
                $this->authorizeStore($user, $name);
                abort_if($row->ciphertext === null, 409, 'An account index is incomplete.');
                $bytes += strlen($row->ciphertext);
                abort_if($bytes > self::MAX_ROOT_BYTES, 413);
                $roots[$name] = ['version' => $row->version, 'ciphertext' => $row->ciphertext];
            }
        }
        $history = [];
        // Check the requested snapshot against the live versions again in the
        // exporting browser once every referenced blob has been read.
        foreach (StoreHistory::query()->where('user_id', $owner)->orderBy('module')->orderBy('version')->cursor() as $row) {
            $name = $row->module;
            if (isset($roots[$name]) && $row->version < $roots[$name]['version']) {
                $bytes += strlen($row->ciphertext);
                abort_if($bytes > self::MAX_ROOT_BYTES, 413);
                $history[$name][] = [
                    'version' => $row->version,
                    'ciphertext' => $row->ciphertext,
                    'saved_at' => $row->created_at?->toIso8601String(),
                ];
            }
        }

        $multipart = AccountTransferMultipart::supported();

        return response()->json([
            'roots' => (object) $roots,
            'history' => (object) $history,
            'mail' => MailMessage::query()->where('user_id', $owner)->count(),
            'owned_spaces' => SharedVault::query()->where('owner_id', $owner)->count(),
            'grants' => SharedVaultMember::query()->where('user_id', $owner)->count(),
            'links' => PublicShare::query()->where('user_id', $owner)->count(),
            'limits' => [
                'archive_bytes' => self::MAX_ARCHIVE_BYTES,
                'object_bytes' => $multipart ? self::MAX_MULTIPART_BYTES : self::MAX_DIRECT_BYTES,
                'objects' => self::MAX_ARCHIVE_OBJECTS,
                'multipart' => $multipart,
                'compact_refs' => true,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    /** @param Builder<*> $query */
    private function rootBytes(Builder $query): int
    {
        $bytes = $query->selectRaw('COALESCE(SUM(LENGTH(ciphertext)), 0) as bytes')->value('bytes');

        return is_numeric($bytes) ? (int) $bytes : 0;
    }

    public function begin(Request $request): JsonResponse
    {
        $owner = $this->requireUser($request)->id;
        abort_unless(Vault::current() !== null, 409);
        $run = DB::transaction(function () use ($owner): AccountTransferRun {
            $this->lockActiveUser($owner);
            $this->assertEmpty($owner);
            $prior = AccountTransferRun::query()->where('user_id', $owner)->lockForUpdate()->first();
            if ($prior !== null) {
                // Refuse to reserve a second physical allocation until the last
                // run's staging bytes are reclaimed. Empty starts can be replaced.
                abort_if($prior->completed_at !== null, 409);
                if (AccountTransferObject::query()->where('run_id', $prior->id)->exists()) {
                    throw new HttpResponseException(response()->json([
                        'error' => 'staging_pending',
                    ], 409)->header('Cache-Control', 'private, no-store'));
                }
                $prior->delete();
            }

            return AccountTransferRun::create([
                'id' => (string) Str::uuid(), 'user_id' => $owner, 'expires_at' => now()->addHour(),
            ]);
        });

        return response()->json(['id' => $run->id], 201)->header('Cache-Control', 'private, no-store');
    }

    private function run(Request $request, string $id, bool $lock = false): AccountTransferRun
    {
        $query = AccountTransferRun::query()->where('user_id', $this->requireUser($request)->id)->whereKey($id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    private function requirePending(AccountTransferRun $run): void
    {
        abort_if($run->completed_at !== null || $run->expires_at->isPast(), 409);
    }

    public function status(Request $request, string $run): JsonResponse
    {
        $record = $this->run($request, $run);

        return response()->json([
            'state' => $record->completed_at !== null ? 'completed' : ($record->expires_at->isPast() ? 'expired' : 'pending'),
            'stores' => $record->store_count,
            'mail' => $record->mail_count,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function stage(Request $request, string $run, string $module): JsonResponse
    {
        $user = $this->requireUser($request);
        $this->authorizeStore($user, $module);
        $limit = $module === 'mail' ? 32769 : self::MAX_DIRECT_BYTES / 1024;
        abort_if(array_diff(array_keys($request->all()), ['file']) !== [], 422);
        if ($module !== 'mail') {
            $configured = config($module.'.max_upload_mb');
            if (is_numeric($configured) && $configured > 0) {
                $limit = min($limit, (int) $configured * 1024);
            }
        }
        $request->validate(['file' => ['required', 'file', 'max:'.$limit]]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile && $file->getClientOriginalName() === 'blob.enc', 422);
        $size = (int) $file->getSize();
        if ($module === 'mail') {
            $frame = file_get_contents($file->getPathname(), false, null, 0, 28);
            abort_unless(is_string($frame) && SealedMail::validFrame($frame, $size), 422);
        } else {
            abort_unless(SealedStream::valid($file), 422);
        }

        $id = $this->reserveObject($request, $user, $run, $module, $size)->blob;
        // The committed reservation protects the unowned object from sweeps
        // while the actual write is in flight. No quota ledger records exist yet.
        DB::transaction(function () use ($request, $user, $run, $module, $file, $id, $size): void {
            $this->authorizeStore($this->lockActiveUser($user->id), $module);
            $this->requirePending($this->run($request, $run, true));
            $disk = BlobStore::disk();
            $path = BlobRegistry::prefix($module);
            abort_if($disk->putFileAs($path, $file, $id) === false || $disk->size($path.'/'.$id) !== $size, 500);
            abort_unless(AccountTransferObject::query()->whereKey($id)->where('run_id', $run)->update(['ready' => true]) === 1, 409);
        });

        return response()->json(['id' => $id], 201)->header('Cache-Control', 'private, no-store');
    }

    public function multipartBegin(Request $request, string $run, string $module): JsonResponse
    {
        $user = $this->requireUser($request);
        $this->authorizeStore($user, $module);
        abort_unless(AccountTransferMultipart::supported(), 409);
        $request->validate([
            'size' => ['required', 'integer:strict', 'min:'.(1 + AccountTransferMultipart::PART_BYTES), 'max:'.self::MAX_MULTIPART_BYTES],
        ]);
        $reservation = $this->reserveObject($request, $user, $run, $module, $request->integer('size'));
        DB::transaction(function () use ($request, $user, $module, $run, $reservation): void {
            $this->authorizeStore($this->lockActiveUser($user->id), $module);
            $this->requirePending($this->run($request, $run, true));
            $reservation->forceFill(['multipart_upload_id' => AccountTransferMultipart::begin($reservation)])->saveOrFail();
        });

        return response()->json(['id' => $reservation->blob, 'part_size' => AccountTransferMultipart::PART_BYTES], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function multipartPart(Request $request, string $run, string $blob, int $part): JsonResponse
    {
        $request->validate(['chunk' => ['required', 'file', 'max:'.(AccountTransferMultipart::PART_BYTES / 1024)]]);
        $chunk = $request->file('chunk');
        abort_unless($chunk instanceof UploadedFile && $chunk->getClientOriginalName() === 'chunk', 422);

        $etag = DB::transaction(function () use ($request, $run, $blob, $part, $chunk): string {
            $object = $this->multipartObject($request, $run, $blob);
            abort_if($object->ready, 409);
            $remaining = $object->size - ($part - 1) * AccountTransferMultipart::PART_BYTES;
            abort_unless($part >= 1 && $remaining > 0 && $chunk->getSize() === min($remaining, AccountTransferMultipart::PART_BYTES)
                && ($part !== 1 || SealedStream::valid($chunk, true)), 422);
            $body = fopen($chunk->getPathname(), 'rb');
            abort_if($body === false, 500);
            try {
                return AccountTransferMultipart::part($object, $part, $body);
            } finally {
                fclose($body);
            }
        });

        return response()->json(['part' => $part, 'etag' => $etag])->header('Cache-Control', 'private, no-store');
    }

    public function multipartComplete(Request $request, string $run, string $blob): JsonResponse
    {
        /** @var array{parts: list<array{part: int, etag: string}>} $data */
        $data = $request->validate([
            'parts' => ['required', 'array', 'list', 'max:'.(self::MAX_MULTIPART_BYTES / AccountTransferMultipart::PART_BYTES)],
            'parts.*' => ['required', 'array:part,etag'],
            'parts.*.part' => ['required', 'integer:strict', 'min:1'],
            'parts.*.etag' => ['required', 'string', 'max:256'],
        ]);
        DB::transaction(function () use ($request, $run, $blob, $data): void {
            $object = $this->multipartObject($request, $run, $blob);
            $expected = (int) ceil($object->size / AccountTransferMultipart::PART_BYTES);
            abort_unless(array_column($data['parts'], 'part') === range(1, $expected), 422);
            if (! $object->ready) {
                $parts = array_map(fn (array $part): array => ['PartNumber' => $part['part'], 'ETag' => $part['etag']], $data['parts']);
                AccountTransferMultipart::complete($object, $parts);
                $object->forceFill(['ready' => true])->saveOrFail();
            }
        });

        return response()->json(['id' => $blob], 201)->header('Cache-Control', 'private, no-store');
    }

    private function multipartObject(Request $request, string $run, string $id): AccountTransferObject
    {
        $user = $this->lockActiveUser($this->requireUser($request)->id);
        $record = $this->run($request, $run, true);
        $this->requirePending($record);
        $object = AccountTransferObject::query()->where('run_id', $run)->whereKey($id)->whereNotNull('multipart_upload_id')->firstOrFail();
        $this->authorizeStore($user, $object->module);
        $record->forceFill(['expires_at' => now()->addHour()])->saveOrFail();

        return $object;
    }

    private function reserveObject(Request $request, User $user, string $run, string $module, int $size): AccountTransferObject
    {
        return DB::transaction(function () use ($request, $run, $module, $user, $size): AccountTransferObject {
            $lockedUser = $this->lockActiveUser($user->id);
            $this->authorizeStore($lockedUser, $module);
            $record = $this->run($request, $run, true);
            $this->requirePending($record);
            $this->assertEmpty($user->id);
            [$count, $bytes, $modules] = $this->reservationTotals($record);
            abort_if($count >= self::MAX_OBJECTS || $bytes + $size > self::MAX_STAGE_BYTES, 413);
            $modules[$module] = ($modules[$module] ?? 0) + $size;
            $this->assertQuota($lockedUser, $module, $modules[$module]);
            $record->forceFill([
                'expires_at' => now()->addHour(), 'staged_objects' => $count + 1,
                'staged_bytes' => $bytes + $size, 'staged_modules' => $modules,
            ])->saveOrFail();

            return AccountTransferObject::create([
                'blob' => (string) Str::uuid(), 'run_id' => $run, 'module' => $module, 'size' => $size, 'ready' => false,
            ]);
        });
    }

    /** @return array{int, int, array<string, int>} */
    private function reservationTotals(AccountTransferRun $record): array
    {
        if ($record->staged_objects !== null && $record->staged_bytes !== null && $record->staged_modules !== null) {
            return [$record->staged_objects, $record->staged_bytes, $record->staged_modules];
        }

        // Runs begun before the counters were added are initialized under the
        // same locks as new reservations.
        $count = 0;
        $modules = [];
        $groups = DB::table('account_transfer_objects')->where('run_id', $record->id)->groupBy('module')
            ->selectRaw('module, COUNT(*) AS items, SUM(size) AS bytes')->get();
        foreach ($groups as $group) {
            abort_unless(is_string($group->module) && is_numeric($group->items) && is_numeric($group->bytes), 500);
            $count += (int) $group->items;
            $modules[$group->module] = (int) $group->bytes;
        }

        return [$count, array_sum($modules), $modules];
    }

    public function staged(Request $request, string $run, string $blob): StreamedResponse
    {
        $record = $this->run($request, $run);
        $this->requirePending($record);
        $object = AccountTransferObject::query()->where('run_id', $record->id)->whereKey($blob)->where('ready', true)->firstOrFail();
        $this->authorizeStore($this->requireUser($request), $object->module);
        $path = BlobRegistry::prefix($object->module).'/'.$blob;
        $disk = BlobStore::disk();
        abort_unless($disk->exists($path) && $disk->size($path) === $object->size, 404);

        return $disk->response($path, 'blob.enc', [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
        ], 'attachment');
    }

    public function receive(Request $request, string $run): JsonResponse
    {
        $user = $this->requireUser($request);
        abort_unless(Vault::current() !== null, 409);

        abort_if(strlen($request->getContent()) > self::MAX_ROOT_BYTES, 413);
        abort_if(array_diff(array_keys($request->all()), ['roots', 'refs', 'mail']) !== [], 422);
        $incoming = $request->input('refs');
        if (is_array($incoming)) {
            abort_if(count($incoming) > 8, 422);
            $total = 0;
            foreach ($incoming as $group) {
                if (is_array($group) && isset($group['ids']) && is_array($group['ids'])) {
                    $total += count($group['ids']);
                }
            }
            abort_if($total > self::MAX_OBJECTS, 422);
        }
        // Laravel infers an untyped array even with strict nested validation.
        /** @var array{roots: list<ImportRoot>, refs: list<ImportRefs>, mail: list<ImportMail>} $data */
        $data = $request->validate([
            'roots' => ['present', 'array', 'list', 'max:20'],
            'roots.*' => ['required', 'array:store,version,ciphertext,history,refs'],
            'roots.*.store' => ['required', 'distinct', 'string', Rule::in([
                ...array_keys(self::SHARDED),
                ...array_map(static fn (string $key): string => 'store:'.$key, ModuleStoreController::MODULES),
            ])],
            'roots.*.version' => ['required', 'integer:strict', 'min:1', 'max:2147483646'],
            'roots.*.ciphertext' => ['required', 'string', 'max:67108864', SealedPayload::Root],
            'roots.*.refs' => ['present', 'array', 'list', 'max:'.self::MAX_OBJECTS],
            'refs' => ['present', 'array', 'list', 'max:8'],
            'refs.*' => ['required', 'array:module,ids'],
            'refs.*.module' => ['required', 'distinct', 'string', Rule::in([...array_keys(self::SHARDED), 'explore'])],
            'refs.*.ids' => ['required', 'array', 'list', 'max:'.self::MAX_OBJECTS],
            'mail' => ['present', 'array', 'list', 'max:2000'],
            'mail.*' => ['required', 'array:id,folder,saved_at,trashed,sealed_key,dedup,envelope,envelope_key'],
            'mail.*.id' => ['required', 'distinct', 'uuid'],
            'mail.*.folder' => ['required', 'string', 'max:255'],
            'mail.*.saved_at' => ['present', 'nullable', 'date'],
            'mail.*.trashed' => ['required', 'boolean:strict'],
            'mail.*.sealed_key' => ['required', 'string', 'max:2048', SealedPayload::MemberKey],
            'mail.*.dedup' => ['required', 'distinct', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'mail.*.envelope' => ['present', 'nullable', 'string', 'max:65536'],
            'mail.*.envelope_key' => ['present', 'nullable', 'string', 'max:2048', SealedPayload::MemberKey],
            'roots.*.history' => ['present', 'array', 'list', 'max:100'],
            'roots.*.history.*' => ['required', 'array:version,ciphertext,saved_at,refs'],
            'roots.*.history.*.version' => ['required', 'integer:strict', 'min:1', 'max:2147483646'],
            'roots.*.history.*.ciphertext' => ['required', 'string', 'max:67108864', SealedPayload::Root],
            'roots.*.history.*.saved_at' => ['present', 'nullable', 'date'],
            'roots.*.history.*.refs' => ['present', 'array', 'list', 'max:'.self::MAX_OBJECTS],
        ]);
        $roots = $data['roots'];
        $mail = $data['mail'];
        $refs = $data['refs'];
        abort_if($roots === [] && $mail === [], 422);
        // Include explore for tracks and contacts for gallery avatars. Match
        // normal write/reconcile locks so a reference cannot disappear at commit.
        $owner = $user->id;
        $write = fn (): array => DB::transaction(function () use ($request, $owner, $run, $roots, $refs, $mail): array {
            $lockedUser = $this->lockActiveUser($owner);
            $record = $this->run($request, $run, true);
            if ($record->completed_at === null) {
                $this->requirePending($record);
                $this->assertEmpty($owner);
                abort_if($mail !== [] && ! $lockedUser->canModule('mail'), 403);
                foreach ($roots as $root) {
                    $this->authorizeStore($lockedUser, $root['store']);
                }
                foreach ($refs as $entry) {
                    $this->authorizeStore($lockedUser, $entry['module']);
                }
                $this->commit($lockedUser, $record, $roots, $refs, $mail);
                $record->forceFill([
                    'completed_at' => now(), 'expires_at' => now()->addDay(), 'store_count' => count($roots), 'mail_count' => count($mail),
                ])->saveOrFail();
            }

            return ['state' => 'completed', 'stores' => $record->store_count, 'mail' => $record->mail_count];
        });
        foreach (array_reverse(['contacts', 'explore', 'files', 'gallery', 'invoices', 'mail', 'notes', 'passwords']) as $module) {
            $next = $write;
            $write = fn () => BlobWriteLock::run($module, $owner, $next);
        }
        try {
            $receipt = $write();
        } catch (UniqueConstraintViolationException) {
            // A second tab created a destination root during publication.
            abort(409);
        }

        return response()->json($receipt)->header('Cache-Control', 'private, no-store');
    }

    private function lockActiveUser(int $id): User
    {
        $user = User::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        abort_if($user->getAttribute('purge_started_at') !== null, 409);

        return $user;
    }

    private function assertEmpty(int $owner): void
    {
        abort_if(ModuleStore::query()->where('user_id', $owner)->exists()
            || StoreHistory::query()->where('user_id', $owner)->exists()
            || MailMessage::query()->where('user_id', $owner)->exists(), 409);
        foreach (self::SHARDED as $model) {
            abort_if($model::query()->where('user_id', $owner)->exists(), 409);
        }
    }

    /**
     * @param  list<ImportRoot>  $roots
     * @param  list<ImportRefs>  $refs
     * @param  list<ImportMail>  $mail
     */
    private function commit(User $user, AccountTransferRun $record, array $roots, array $refs, array $mail): void
    {
        $owner = $user->id;
        $claimed = [];
        foreach ($refs as $entry) {
            foreach ($entry['ids'] as $id) {
                abort_unless(is_string($id) && Str::isUuid($id) && ! isset($claimed[$id]), 422);
                $claimed[$id] = $entry['module'];
            }
        }
        $ordinals = array_keys($claimed);
        foreach ($mail as $message) {
            abort_if(isset($claimed[$message['id']]), 422);
            $claimed[$message['id']] = 'mail';
        }
        $objects = AccountTransferObject::query()->where('run_id', $record->id);
        abort_unless(count($claimed) <= self::MAX_OBJECTS && count($claimed) === $objects->count(), 422);

        $totals = [];
        foreach ($objects->cursor() as $object) {
            abort_unless($object->ready && ($claimed[$object->blob] ?? null) === $object->module, 422);
            $totals[$object->module] = ($totals[$object->module] ?? 0) + $object->size;
        }
        $referenceCount = 0;
        $seen = [];
        foreach ($roots as $root) {
            $previous = 0;
            foreach ([...$root['history'], $root] as $entry) {
                abort_if($entry['version'] <= $previous || $entry['version'] > $root['version'], 422);
                $previous = $entry['version'];
                $pinned = $this->historyRefs($entry['refs'], $claimed, $ordinals);
                $referenceCount += count($pinned);
                abort_if($referenceCount > self::MAX_HISTORY_REFERENCES, 413);
                $seen += $pinned;
            }
        }
        foreach ($claimed as $id => $module) {
            abort_if($module !== 'mail' && ! isset($seen[$id]), 422);
        }
        foreach ($totals as $module => $size) {
            $this->assertQuota($user, $module, $size);
        }
        $mailSizes = [];
        $rows = [];
        $created = now();
        foreach ($objects->lazyById(200, 'blob') as $object) {
            $module = $object->module;
            // No staged id is visible through a normal raw endpoint before this transaction.
            $rows[$module][] = ['blob' => $object->blob, 'user_id' => $owner, 'size' => $object->size, 'created_at' => $created];
            if (count($rows[$module]) === 200) {
                BlobRegistry::model($module)::query()->insert($rows[$module]);
                $rows[$module] = [];
            }
            if ($module === 'mail') {
                $mailSizes[$object->blob] = $object->size;
            }
        }
        foreach ($rows as $module => $pending) {
            if ($pending !== []) {
                BlobRegistry::model($module)::query()->insert($pending);
            }
        }
        foreach ($mail as $message) {
            if ($message['envelope'] !== null || $message['envelope_key'] !== null) {
                $bytes = base64_decode($message['envelope'] ?? '', true);
                abort_unless(is_string($bytes) && SealedMail::validFrame($bytes, strlen($bytes))
                    && is_string($message['envelope_key']), 422);
            }
            $row = new MailMessage([
                'id' => $message['id'], 'folder' => $message['folder'], 'size' => $mailSizes[$message['id']],
                'sealed_key' => $message['sealed_key'], 'content_hash' => $message['dedup'],
                'created_at' => $message['saved_at'], 'envelope' => $message['envelope'],
                'envelope_key' => $message['envelope_key'],
            ]);
            $row->forceFill(['user_id' => $owner, 'trashed_at' => $message['trashed'] ? now() : null])->saveOrFail();
        }
        foreach ($roots as $root) {
            $name = $root['store'];
            foreach ($root['history'] as $entry) {
                $snapshot = StoreHistory::create([
                    'user_id' => $owner, 'module' => $name, 'version' => $entry['version'],
                    'ciphertext' => $entry['ciphertext'], 'created_at' => $entry['saved_at'],
                ]);
                $this->preserveSnapshot($snapshot, $this->historyRefs($entry['refs'], $claimed, $ordinals));
            }
            $record = ['user_id' => $owner, 'version' => $root['version'], 'ciphertext' => $root['ciphertext']];
            if (isset(self::SHARDED[$name])) {
                $model = self::SHARDED[$name];
                $model::query()->create($record);
            } else {
                ModuleStore::query()->create($record + ['module' => substr($name, 6)]);
            }
            $snapshot = StoreHistory::create($record + ['module' => $name, 'created_at' => now()]);
            $this->preserveSnapshot($snapshot, $this->historyRefs($root['refs'], $claimed, $ordinals));
        }
    }

    /**
     * @param  array<mixed>  $groups
     * @param  array<string, string>  $claimed
     * @param  list<string>  $ordinals
     * @return array<string, string>
     */
    private function historyRefs(array $groups, array $claimed, array $ordinals): array
    {
        $refs = [];
        if (is_int($groups[0] ?? null)) {
            foreach ($groups as $position) {
                abort_unless(is_int($position) && isset($ordinals[$position]), 422);
                $id = $ordinals[$position];
                abort_if(isset($refs[$id]), 422);
                $refs[$id] = $claimed[$id];
            }

            return $refs;
        }
        abort_if(count($groups) > 8, 422);
        foreach ($groups as $group) {
            abort_unless(is_array($group) && count($group) === 2 && is_string($group['module'] ?? null)
                && $group['module'] !== 'mail' && is_array($group['ids'] ?? null)
                && array_is_list($group['ids']) && count($group['ids']) <= self::MAX_OBJECTS, 422);
            foreach ($group['ids'] as $id) {
                abort_unless(is_string($id) && ($claimed[$id] ?? null) === $group['module'] && ! isset($refs[$id]), 422);
                $refs[$id] = $group['module'];
            }
        }

        return $refs;
    }

    /** @param array<string, string> $refs */
    private function preserveSnapshot(StoreHistory $snapshot, array $refs): void
    {
        $rows = [];
        foreach ($refs as $id => $module) {
            $rows[] = ['store_history_id' => $snapshot->id, 'module' => $module, 'blob' => $id];
            if (count($rows) === 300) {
                DB::table('transfer_history_blobs')->insert($rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            DB::table('transfer_history_blobs')->insert($rows);
        }
    }

    private function assertQuota(User $user, string $module, int $size): void
    {
        $quota = match ($module) {
            'files' => $user->effectiveFilesQuotaMb(),
            'gallery' => $user->effectiveGalleryQuotaMb(),
            default => config($module.'.quota_mb', 0),
        };
        $ledger = BlobRegistry::model($module);
        $used = $ledger::query()->where('user_id', $user->id)->sum('size');
        if ($module === 'files') {
            $used += SharedFolderBlob::query()->where('owner_id', $user->id)->sum('size');
        }
        abort_if(is_numeric($quota) && $quota > 0 && $used + $size > $quota * 1024 * 1024, 413);
    }

    private function authorizeStore(User $user, string $name): void
    {
        $name = str_starts_with($name, 'store:') ? substr($name, 6) : $name;
        $module = match ($name) {
            'profile', 'sharing' => null,
            'company', 'invoices' => 'finance',
            'mailkeys', 'mailstate' => 'mail',
            default => $name,
        };
        abort_if($module !== null && ! $user->canModule($module), 403);
    }
}
