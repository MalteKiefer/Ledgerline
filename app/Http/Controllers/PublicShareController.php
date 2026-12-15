<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\PublicShare;
use App\Support\PublicShareBlob;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Unauthenticated public gallery-album share links (/s/{token}). The server is
 * blind: it holds the sealed share manifest and streams opaque ciphertext blobs
 * from the owner's allow-list. The decryption key lives only in the URL fragment
 * (never sent here), so the browser does all rendering. Protected links use a client-side KDF.
 */
class PublicShareController extends Controller
{
    /** The share landing page (shell only; the browser fetches the rest). The
     *  gallery and file/folder shares use different viewer shells. */
    public function show(string $token): View
    {
        $share = $this->resolve($token);
        $view = $share !== null && $share->kind !== 'gallery_album' ? 'public.file-share' : 'public.share';

        return view($view, [
            'token' => $share?->token ?? $token,
            'found' => $share !== null,
            'expired' => $share !== null && $share->isExpired(),
            'needsPassword' => $share !== null && $share->needsPassword(),
        ]);
    }

    /** Access state for the client (does it need a password, is it unlocked?). */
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
            'needsPassword' => $share->needsPassword(),
            'unlocked' => ! $share->needsPassword(),
            'allowDownload' => $share->allow_download,
        ]);
    }

    /** The sealed (client-decryptable) share manifest — only past the gate. */
    public function manifest(Request $request, string $token): JsonResponse
    {
        $share = $this->resolve($token);
        abort_if($share === null || $share->isExpired(), 404);
        abort_if($share->needsPassword(), 403);

        // Count one view per session, not per manifest poll.
        $counted = 'share_viewed.'.$share->id;
        if (! $request->session()->get($counted)) {
            $request->session()->put($counted, true);
            $share->forceFill(['views' => $share->views + 1, 'last_viewed_at' => now()])->saveQuietly();
        }

        return response()->json([
            'sealed' => $share->sealed_manifest,
            'allowDownload' => $share->allow_download,
        ]);
    }

    /** Stream one opaque ciphertext blob from the share's allow-list. */
    public function blob(string $token, string $ref): StreamedResponse
    {
        $share = $this->resolve($token);
        abort_if($share === null || $share->isExpired(), 404);
        abort_if($share->needsPassword(), 403);

        return PublicShareBlob::response($share, $ref);
    }

    private function resolve(string $token): ?PublicShare
    {
        if (! preg_match('/^[A-Za-z0-9]{1,32}$/', $token)) {
            return null;
        }

        return PublicShare::where('token', $token)->first();
    }
}
