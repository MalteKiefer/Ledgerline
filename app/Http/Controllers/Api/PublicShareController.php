<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PublicShare;
use App\Support\BlobRegistry;
use App\Support\BlobStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serve ciphertext only. Legacy grants cannot unlock a server password. */
class PublicShareController extends Controller
{
    public function meta(string $token): JsonResponse
    {
        $share = $this->resolve($token);

        if ($share === null) {
            return response()->json(['found' => false], 404);
        }

        if ($share->isExpired()) {
            return response()->json(['found' => true, 'expired' => true], 410);
        }

        return response()->json([
            'found' => true,
            'expired' => false,
            'kind' => $share->kind,
            'needs_password' => $share->needsPassword(),
            'allow_download' => $share->allow_download,
        ]);
    }

    public function manifest(string $token): JsonResponse
    {
        $share = $this->resolve($token);

        if ($share === null || $share->isExpired()) {
            abort(404);
        }

        abort_if($share->needsPassword(), 403);

        // Count view once per client per manifest fetch — best-effort, not
        // session-deduplicated on the API (acceptable; native clients call once).
        $share->forceFill(['views' => $share->views + 1, 'last_viewed_at' => now()])->saveQuietly();

        return response()->json([
            'sealed' => $share->sealed_manifest,
            'allow_download' => $share->allow_download,
        ]);
    }

    // ───────────────────────────────────────────────────────────────── blob ───

    public function blob(string $token, string $ref): StreamedResponse
    {
        $share = $this->resolve($token);

        if ($share === null || $share->isExpired()) {
            abort(404);
        }

        abort_if($share->needsPassword(), 403);

        // Preview-only album manifests and allowlists exclude originals.
        // Match the web viewer's access to the selected encrypted previews.
        abort_if(! $share->allow_download && $share->kind !== 'gallery_album', 403);

        if (! Str::isUuid($ref)) {
            abort(404);
        }

        if (! in_array($ref, $share->blob_refs ?? [], true)) {
            abort(404);
        }

        [$prefix, $ledgerClass] = $this->blobSource($share);

        if (! $ledgerClass::where('blob', $ref)->where('user_id', $share->user_id)->exists()) {
            abort(404);
        }

        $disk = BlobStore::disk();
        $path = $prefix.'/'.$ref;

        if (! $disk->exists($path)) {
            abort(404);
        }

        return BlobStore::immutableResponse(
            $disk->response($path, 'file', ['Content-Type' => 'application/octet-stream'], 'attachment'),
            $ref,
        );
    }

    private function resolve(string $token): ?PublicShare
    {
        if (! preg_match('/^[A-Za-z0-9]{1,32}$/', $token)) {
            return null;
        }

        return PublicShare::where('token', $token)->first();
    }

    /** @return array{string, class-string<Model>} */
    private function blobSource(PublicShare $share): array
    {
        $module = $share->kind === 'gallery_album' ? 'gallery' : 'files';

        return [BlobRegistry::prefix($module), BlobRegistry::model($module)];
    }
}
