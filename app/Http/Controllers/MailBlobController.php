<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\MailBlob;
use App\Models\MailMessage;
use App\Support\BlobAudit;
use App\Support\BlobWriteLock;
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

        $existing = MailMessage::query()->ownedBy($user->id)->where('content_hash', $tag)->first();
        if ($existing !== null) {
            return $this->duplicate($request, $existing);
        }
        $quota = $this->quotaBytes($user->id);
        abort_if($quota > 0 && $this->usedBytesFor($request) + $size > $quota, 413, __('files.quota_exceeded'));
        $disk = $this->disk();
        try {
            // Stage a unique object without holding a database lock. Recheck both
            // deduplication and quota after taking the owner lock.
            abort_if($disk->putFileAs('mail', $file, $id) === false || $disk->size($path) !== $size, 500, __('files.upload_failed'));
            $result = DB::transaction(function () use ($user, $request, $size, $key, $tag, $id): JsonResponse|MailMessage {
                $user->newQuery()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $duplicate = MailMessage::query()->ownedBy($user->id)->where('content_hash', $tag)->first();
                if ($duplicate !== null) {
                    return $duplicate;
                }
                $quota = $this->quotaBytes($user->id);
                abort_if($quota > 0 && $this->usedBytesFor($request) + $size > $quota, 413, __('files.quota_exceeded'));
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
            if ($result instanceof MailMessage) {
                $disk->delete($path);

                return $this->duplicate($request, $result);
            }

            return $result;
        } catch (\Throwable $e) {
            // A lost commit acknowledgement must never cause us to erase a committed message.
            if (! MailBlob::query()->whereKey($id)->exists()) {
                $this->disk()->delete($path);
            }
            throw $e;
        }
    }

    /** Stage a sealed RFC822 blob before an atomic account transfer publishes it. */
    public function stageTransfer(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);
        $request->validate(['file' => ['required', 'file', 'max:32769']]);
        abort_if(array_diff(array_keys($request->all()), ['file']) !== [], 422);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile && $file->getClientOriginalName() === 'blob.enc', 422);
        $size = (int) $file->getSize();
        $header = file_get_contents($file->getPathname(), false, null, 0, 28);
        abort_unless(is_string($header) && SealedMail::validFrame($header, $size), 422);
        $id = (string) Str::uuid();
        $path = 'mail/'.$id;
        $disk = $this->disk();

        try {
            abort_if($disk->putFileAs('mail', $file, $id) === false || $disk->size($path) !== $size, 500);
            BlobWriteLock::run('mail', $user->id, function () use ($user, $request, $size, $id): void {
                DB::transaction(function () use ($user, $request, $size, $id): void {
                    $user->newQuery()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                    $quota = $this->quotaBytes($user->id);
                    abort_if($quota > 0 && $this->usedBytesFor($request) + $size > $quota, 413);
                    MailBlob::create(['user_id' => $user->id, 'blob' => $id, 'size' => $size, 'created_at' => now()]);
                });
            });
        } catch (\Throwable $e) {
            if (! MailBlob::query()->whereKey($id)->exists()) {
                $disk->delete($path);
            }
            throw $e;
        }

        return response()->json(['id' => $id], 201);
    }

    private function duplicate(Request $request, MailMessage $message): JsonResponse
    {
        $path = 'mail/'.$message->id;
        abort_unless($this->scopeLedger($request)->whereKey($message->id)->exists()
            && $this->disk()->exists($path)
            && $this->disk()->size($path) === $message->size, 409);

        return response()->json(['id' => $message->id, 'duplicate' => true]);
    }
}
