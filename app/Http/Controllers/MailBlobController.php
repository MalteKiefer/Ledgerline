<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\MailBlob;
use App\Models\MailMessage;
use App\Support\BlobAudit;
use App\Support\Mail\SealedMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @extends BlobStoreController<MailBlob> */
class MailBlobController extends BlobStoreController
{
    /** @return class-string<MailBlob> */
    protected function blobModel(): string
    {
        return MailBlob::class;
    }

    protected function module(): string
    {
        return 'mail';
    }

    public function import(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);
        $request->validate([
            'file' => ['required', 'file', 'max:32769'],
            'sealed_key' => ['required', 'string', 'max:2048'],
            'dedup' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        abort_if(array_diff(array_keys($request->all()), ['file', 'sealed_key', 'dedup']) !== [], 422);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile && $file->getClientOriginalName() === 'sealed.bin', 422);
        $size = (int) $file->getSize();
        $header = file_get_contents($file->getPathname(), false, null, 0, 28);
        $key = $request->string('sealed_key')->value();
        abort_unless($header !== false && SealedMail::validFrame($header, $size) && SealedMail::validKey($key), 422);
        $tag = $request->string('dedup')->value();
        $id = (string) Str::uuid();
        $path = 'mail/'.$id;

        // Serialize imports for one owner. A retry of an acknowledged or interrupted
        // upload must not create another archive entry or replace an immutable blob.
        try {
            return DB::transaction(function () use ($user, $request, $file, $size, $key, $tag, $id, $path): JsonResponse {
                $user->newQuery()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $existing = MailMessage::query()->ownedBy($user->id)->where('content_hash', $tag)->first();
                if ($existing !== null) {
                    // A missing archive is not a successful retry. Keep the
                    // original immutable row for recovery from a known backup.
                    $existingPath = 'mail/'.$existing->id;
                    abort_unless($this->scopeLedger($request)->whereKey($existing->id)->exists()
                        && $this->disk()->exists($existingPath)
                        && $this->disk()->size($existingPath) === $existing->size, 409);

                    return response()->json(['id' => $existing->id, 'duplicate' => true]);
                }
                $quota = $this->quotaBytes($user->id);
                abort_if($quota > 0 && $this->usedBytesFor($request) + $size > $quota, 413, __('files.quota_exceeded'));
                $disk = $this->disk();
                abort_if($disk->putFileAs('mail', $file, $id) === false || $disk->size($path) !== $size, 500, __('files.upload_failed'));
                $now = now();
                MailBlob::create(['user_id' => $user->id, 'blob' => $id, 'size' => $size, 'created_at' => $now]);
                $message = new MailMessage([
                    'id' => $id, 'folder' => 'INBOX', 'size' => $size, 'sealed_key' => $key,
                    'content_hash' => $tag, 'created_at' => $now,
                ]);
                $message->forceFill(['user_id' => $user->id]);
                $message->saveOrFail();
                BlobAudit::record('create', 'mail', ['blob' => $id, 'size' => $size, 'user_id' => $user->id, 'reason' => 'upload']);

                return response()->json(['id' => $id, 'duplicate' => false], 201);
            });
        } catch (\Throwable $e) {
            // A lost commit acknowledgement must never cause us to erase a committed message.
            if (! MailBlob::query()->whereKey($id)->exists()) {
                $this->disk()->delete($path);
            }
            throw $e;
        }
    }
}
