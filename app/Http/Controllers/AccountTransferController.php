<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ContactsStore;
use App\Models\FilesStore;
use App\Models\GalleryStore;
use App\Models\InvoicesStore;
use App\Models\MailBlob;
use App\Models\MailMessage;
use App\Models\ModuleStore;
use App\Models\NotesStore;
use App\Models\PasswordsStore;
use App\Models\PublicShare;
use App\Models\SharedVault;
use App\Models\SharedVaultMember;
use App\Models\StoreHistory;
use App\Models\User;
use App\Models\Vault;
use App\Rules\SealedPayload;
use App\Support\BlobRegistry;
use App\Support\BlobWriteLock;
use App\Support\Mail\SealedMail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Move encrypted roots between vaults. The browser handles all key changes.
 *
 * @phpstan-type ImportHistory array{version: int, ciphertext: string, saved_at: ?string}
 * @phpstan-type ImportRoot array{store: string, version: int, ciphertext: string, history: list<ImportHistory>}
 * @phpstan-type ImportRefs array{module: string, ids: list<string>}
 * @phpstan-type ImportMail array{id: string, folder: string, saved_at: ?string, trashed: bool, sealed_key: string, dedup: string, envelope: ?string, envelope_key: ?string}
 */
final class AccountTransferController extends Controller
{
    private const MAX_ROOT_BYTES = 16 * 1024 * 1024;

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

        return response()->json([
            'roots' => (object) $roots,
            'history' => (object) $history,
            'mail' => MailMessage::query()->where('user_id', $owner)->count(),
            'owned_spaces' => SharedVault::query()->where('owner_id', $owner)->count(),
            'grants' => SharedVaultMember::query()->where('user_id', $owner)->count(),
            'links' => PublicShare::query()->where('user_id', $owner)->count(),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** @param Builder<*> $query */
    private function rootBytes(Builder $query): int
    {
        $bytes = $query->selectRaw('COALESCE(SUM(LENGTH(ciphertext)), 0) as bytes')->value('bytes');

        return is_numeric($bytes) ? (int) $bytes : 0;
    }

    public function receive(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);
        abort_unless(Vault::current() !== null, 409);

        abort_if(strlen($request->getContent()) > self::MAX_ROOT_BYTES, 413);
        abort_if(array_diff(array_keys($request->all()), ['roots', 'refs', 'mail']) !== [], 422);
        // Laravel infers an untyped array even with strict nested validation.
        /** @var array{roots: list<ImportRoot>, refs: list<ImportRefs>, mail: list<ImportMail>} $data */
        $data = $request->validate([
            'roots' => ['present', 'array', 'list', 'max:20'],
            'roots.*' => ['required', 'array:store,version,ciphertext,history'],
            'roots.*.store' => ['required', 'distinct', 'string', Rule::in([
                ...array_keys(self::SHARDED),
                ...array_map(static fn (string $key): string => 'store:'.$key, ModuleStoreController::MODULES),
            ])],
            'roots.*.version' => ['required', 'integer:strict', 'min:1', 'max:2147483646'],
            'roots.*.ciphertext' => ['required', 'string', 'max:67108864', SealedPayload::Root],
            'refs' => ['present', 'array', 'list', 'max:8'],
            'refs.*' => ['required', 'array:module,ids'],
            'refs.*.module' => ['required', 'distinct', 'string', Rule::in([...array_keys(self::SHARDED), 'explore'])],
            'refs.*.ids' => ['required', 'array', 'list', 'max:2000'],
            'refs.*.ids.*' => ['uuid'],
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
            'roots.*.history.*' => ['required', 'array:version,ciphertext,saved_at'],
            'roots.*.history.*.version' => ['required', 'integer:strict', 'min:1', 'max:2147483646'],
            'roots.*.history.*.ciphertext' => ['required', 'string', 'max:67108864', SealedPayload::Root],
            'roots.*.history.*.saved_at' => ['present', 'nullable', 'date'],
        ]);
        $roots = $data['roots'];
        $mail = $data['mail'];
        $refs = $data['refs'];
        abort_if($roots === [] && $mail === [], 422);
        abort_if($mail !== [] && ! $user->canModule('mail'), 403);
        foreach ($roots as $root) {
            $this->authorizeStore($user, $root['store']);
        }
        foreach ($refs as $entry) {
            $this->authorizeStore($user, $entry['module']);
        }

        // Include explore for tracks and contacts for gallery avatars. Match
        // normal write/reconcile locks so a reference cannot disappear at commit.
        $owner = $user->id;
        $write = fn () => DB::transaction(fn () => $this->commit($owner, $roots, $refs, $mail));
        foreach (array_reverse(['contacts', 'explore', 'files', 'gallery', 'invoices', 'mail', 'notes', 'passwords']) as $module) {
            $next = $write;
            $write = fn () => BlobWriteLock::run($module, $owner, $next);
        }
        try {
            $write();
        } catch (UniqueConstraintViolationException) {
            // A second tab created a destination root during publication.
            abort(409);
        }

        return response()->json(['stores' => count($roots), 'mail' => count($mail)])->header('Cache-Control', 'private, no-store');
    }

    /**
     * @param  list<ImportRoot>  $roots
     * @param  list<ImportRefs>  $refs
     * @param  list<ImportMail>  $mail
     */
    private function commit(int $owner, array $roots, array $refs, array $mail): void
    {
        User::query()->whereKey($owner)->lockForUpdate()->firstOrFail();
        abort_if(ModuleStore::query()->where('user_id', $owner)->exists()
            || StoreHistory::query()->where('user_id', $owner)->exists()
            || MailMessage::query()->where('user_id', $owner)->exists()
            || SharedVault::query()->where('owner_id', $owner)->exists(), 409);
        foreach (self::SHARDED as $model) {
            abort_if($model::query()->where('user_id', $owner)->exists(), 409);
        }
        foreach ($refs as $entry) {
            $ledger = BlobRegistry::model($entry['module']);
            foreach (array_chunk(array_unique($entry['ids']), 500) as $batch) {
                $present = $ledger::query()->where('user_id', $owner)->whereIn('blob', $batch)->lockForUpdate()->pluck('blob');
                abort_unless($present->count() === count($batch), 422);
            }
        }
        foreach ($mail as $message) {
            $staged = MailBlob::query()->where('user_id', $owner)->whereKey($message['id'])->first();
            abort_unless($staged !== null, 422);
            if ($message['envelope'] !== null || $message['envelope_key'] !== null) {
                $bytes = base64_decode($message['envelope'] ?? '', true);
                abort_unless(is_string($bytes) && SealedMail::validFrame($bytes, strlen($bytes))
                    && is_string($message['envelope_key']), 422);
            }
            $row = new MailMessage([
                'id' => $message['id'], 'folder' => $message['folder'], 'size' => $staged->size,
                'sealed_key' => $message['sealed_key'], 'content_hash' => $message['dedup'],
                'created_at' => $message['saved_at'], 'envelope' => $message['envelope'],
                'envelope_key' => $message['envelope_key'],
            ]);
            $row->forceFill(['user_id' => $owner, 'trashed_at' => $message['trashed'] ? now() : null])->saveOrFail();
        }
        foreach ($roots as $root) {
            $name = $root['store'];
            $previous = 0;
            foreach ($root['history'] as $entry) {
                abort_unless($entry['version'] > $previous && $entry['version'] < $root['version'], 422);
                $previous = $entry['version'];
                StoreHistory::create([
                    'user_id' => $owner, 'module' => $name, 'version' => $entry['version'],
                    'ciphertext' => $entry['ciphertext'], 'created_at' => $entry['saved_at'],
                ]);
            }
            $record = ['user_id' => $owner, 'version' => $root['version'], 'ciphertext' => $root['ciphertext']];
            if (isset(self::SHARDED[$name])) {
                $model = self::SHARDED[$name];
                $model::query()->create($record);
            } else {
                ModuleStore::query()->create($record + ['module' => substr($name, 6)]);
            }
            StoreHistory::create($record + ['module' => $name, 'created_at' => now()]);
        }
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
