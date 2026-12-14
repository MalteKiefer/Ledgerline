<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Models\AuditLog;
use App\Models\PublicShare;
use App\Models\PublicShareBlobBinding;
use App\Rules\SealedPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Owner-side CRUD for public share links, shared by the gallery and files
 * controllers. The client seals the share manifest (the shared item's structure
 * + each blob's per-file key re-wrapped under the link's fragment key) before it
 * arrives, so every persisted field is either ciphertext or a coarse access
 * control. Explicitly owner-scoped — PublicShare has no global read scope so the
 * public routes can resolve a link without an authenticated user.
 */
trait ManagesPublicShares
{
    /** @return array<string, mixed> */
    protected function shareRules(): array
    {
        $maxManifest = config('gallery.share_max_manifest_bytes');
        $maxBlobs = config('gallery.share_max_blobs');

        return [
            'sealed_manifest' => ['bail', 'required', 'string', 'max:'.(is_numeric($maxManifest) ? (int) $maxManifest : 0), SealedPayload::PublicShare],
            'blob_refs' => ['required', 'array', 'max:'.(is_numeric($maxBlobs) ? (int) $maxBlobs : 0)],
            'blob_refs.*' => ['string', 'uuid'],
            'allow_download' => ['boolean'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'password' => ['prohibited'],
        ];
    }

    protected function createShare(Request $request, string $kind): JsonResponse
    {
        $user = $this->requireUser($request);
        abort_if($request->filled('password'), 410, 'Protect share keys on the client.');
        $request->validate($this->shareRules());

        $token = $this->uniqueShareToken();
        $share = new PublicShare;
        $share->token = $token;
        $share->user_id = (int) $user->id;
        $share->kind = $kind;
        $this->applyShareData($share, $request);
        $share->save();

        // NEVER log the full token — it grants access. Log the row id + kind only.
        AuditLog::record('share.public.created', $share, [
            'kind' => $kind,
        ]);

        return response()->json(['token' => $token, 'version' => (int) $share->version]);
    }

    /** Fetch the current revision when upgrading an older local share record. */
    public function version(Request $request, string $token): JsonResponse
    {
        $share = $this->ownedShare($request, $token);

        return response()->json(['version' => $share->version])
            ->header('Cache-Control', 'no-store');
    }

    protected function updateShareRecord(Request $request, string $token): JsonResponse
    {
        return DB::transaction(function () use ($request, $token): JsonResponse {
            $share = $this->ownedShare($request, $token, lock: true);
            abort_if($request->filled('password'), 410, 'Protect share keys on the client.');
            $request->validate($this->shareRules() + [
                'clear_password' => ['boolean'],
                'expected_version' => ['required', 'integer', 'min:0'],
            ]);

            if ($share->version !== $request->integer('expected_version')) {
                return response()->json(['error' => 'version_conflict', 'version' => $share->version], 409);
            }

            $this->applyShareData($share, $request);
            if ($request->boolean('clear_password')) {
                $share->password_hash = null;
            }
            $share->version++;
            $share->save();
            PublicShareBlobBinding::query()->where('public_share_id', $share->getKey())
                ->whereNotIn('ref', $share->blob_refs)->delete();

            return response()->json(['token' => $share->token, 'version' => $share->version]);
        });
    }

    /**
     * Copy the already-validated (and thus type-checked) share fields onto the
     * model, reading each through a typed request accessor so nothing is `mixed`.
     */
    private function applyShareData(PublicShare $share, Request $request): void
    {
        $share->sealed_manifest = $request->string('sealed_manifest')->value();

        /** @var list<string> $refs */
        $refs = array_values(array_unique($request->collect('blob_refs')
            ->map(fn (mixed $v): string => is_string($v) ? $v : '')
            ->all()));
        $share->blob_refs = $refs;

        $share->allow_download = $request->boolean('allow_download');

        // 'expires_at' passed the 'nullable|date' rule; date() yields Carbon|null.
        $share->expires_at = $request->date('expires_at');
    }

    protected function destroyShareRecord(Request $request, string $token): JsonResponse
    {
        DB::transaction(function () use ($request, $token): void {
            $this->ownedShare($request, $token, lock: true)->delete();
        });

        return response()->json(['ok' => true]);
    }

    private function ownedShare(Request $request, string $token, bool $lock = false): PublicShare
    {
        $user = $this->requireUser($request);

        return PublicShare::query()
            ->where('token', $token)
            ->where('user_id', (int) $user->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->firstOrFail();
    }

    private function uniqueShareToken(): string
    {
        do {
            $token = Str::random(22);
        } while (PublicShare::where('token', $token)->exists());

        return $token;
    }
}
