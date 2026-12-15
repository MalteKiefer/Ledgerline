<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\SharedVault;
use App\Models\SharedVaultStore;
use App\Rules\SealedPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Opaque zero-knowledge sealed manifest store for a shared password-Tresor.
 *
 * The server only ever stores and returns ciphertext + a version counter.
 * No content, structure or item counts are server-visible. The optimistic-
 * concurrency protocol prevents two concurrent writers from silently clobbering
 * each other: the client sends the version it based its edit on; a mismatch
 * means another device wrote in between, so we reject with 409 and return the
 * current state so the client can re-load + re-apply its changes.
 *
 * This mirrors the SealedManifestStore trait used by StoreController and
 * GalleryStoreController but is intentionally NOT implemented via that trait
 * because the shared vault store uses a vault-scoped (vault_id) row rather than
 * a per-user row, and requires vault-level authorization.
 */
class SharedVaultStoreController extends Controller
{
    /**
     * Return the vault's current sealed manifest and version.
     *
     * Requires `view` ability on the vault. Sends Cache-Control: no-store to
     * keep the ciphertext off shared caches.
     */
    public function show(Request $request, SharedVault $vault): JsonResponse
    {
        $this->authorize('view', $vault);

        $row = SharedVaultStore::find($vault->id);

        return response()->json([
            'sealed_manifest' => $row?->sealed_manifest,
            'version' => (int) ($row?->version ?? 0),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    /**
     * Save a new sealed manifest.
     *
     * Requires `update` ability on the vault.
     * Optimistic concurrency: the client sends the version it based its edit on.
     * If the stored version differs, return 409 with the current version and
     * sealed manifest so the client can re-load and re-apply.
     */
    public function save(Request $request, SharedVault $vault): JsonResponse
    {
        $this->authorize('update', $vault);

        $manifestMax = config('vault.manifest_max_bytes');
        $request->validate([
            'sealed_manifest' => ['bail', 'required', 'string', 'max:'.(is_numeric($manifestMax) ? (int) $manifestMax : 0), SealedPayload::Root],
            'expected_version' => ['required', 'integer', 'min:0'],
        ]);

        $result = SharedVaultStore::tryWrite(
            $vault->id,
            $request->string('sealed_manifest')->value(),
            $request->integer('expected_version'),
            function () use ($vault): void {
                $this->authorize('update', $vault->refresh());
            },
        );

        if ($result['conflict']) {
            return response()->json([
                'version' => $result['version'],
                'sealed_manifest' => $result['sealed_manifest'],
            ], 409);
        }

        return response()->json(['version' => $result['version']]);
    }
}
