<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\KeyMaterial;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Manages the user's x25519 identity keypair (used for ZK vault-key wrapping).
 *
 * Identity keys are write-once: once a public key is registered it cannot be
 * overwritten by a different key (doing so would invalidate all existing vault
 * invitations the user holds). A re-publish of the same public key is idempotent
 * and succeeds so that clients can safely retry on network errors.
 */
class UserKeyController extends Controller
{
    /**
     * Return the current user's published identity key material so the browser
     * can recover the wrapped private key on a second device without regenerating.
     *
     * Returns null fields when no identity key has been published yet.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);

        return response()->json([
            'public_key' => $user->x25519_public_key,
            'wrapped_secret_key' => $user->wrapped_x25519_secret_key,
            'fingerprint' => $user->public_key_fingerprint,
            // Store v3 (§6.3): post-quantum ML-KEM-768 identity material.
            'mlkem_public_key' => $user->mlkem_public_key,
            'wrapped_mlkem_secret_key' => $user->wrapped_mlkem_secret_key,
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Publish (or re-publish) the authenticated user's x25519 identity keypair.
     *
     * Returns 200 OK on first publish or same-key idempotent re-publish.
     * Returns 409 Conflict when the stored public key differs from the incoming one.
     */
    public function store(Request $request): JsonResponse
    {
        $fields = ['public_key', 'wrapped_secret_key', 'fingerprint', 'mlkem_public_key', 'wrapped_mlkem_secret_key'];
        abort_if(array_diff(array_keys($request->all()), $fields) !== [], 422);
        foreach ($fields as $field) {
            $value = $request->input($field);
            abort_unless(is_string($value) && strlen($value) <= 1600, 422);
        }
        $publicKey = $request->string('public_key')->value();
        $mlkemPublicKey = $request->string('mlkem_public_key')->value();
        $ec = KeyMaterial::decode($publicKey, 32);
        $pq = KeyMaterial::decode($mlkemPublicKey, 1184);
        abort_if($ec === null || $pq === null, 422);
        $fingerprint = bin2hex(sodium_crypto_generichash($ec.$pq, '', 16));
        abort_unless($fingerprint === $request->input('fingerprint'), 422);
        $wrapped = $request->string('wrapped_secret_key')->value();
        $wrappedSeed = $request->string('wrapped_mlkem_secret_key')->value();
        abort_unless(KeyMaterial::wrapped($wrapped, 32) && KeyMaterial::wrapped($wrappedSeed, 64), 422);

        $identity = [
            'x25519_public_key' => $publicKey,
            'wrapped_x25519_secret_key' => $wrapped,
            'public_key_fingerprint' => $fingerprint,
            'mlkem_public_key' => $mlkemPublicKey,
            'wrapped_mlkem_secret_key' => $wrappedSeed,
        ];
        $id = $this->requireUser($request)->id;

        return DB::transaction(function () use ($id, $identity, $fingerprint): JsonResponse {
            $user = User::query()->lockForUpdate()->findOrFail($id);
            foreach ($identity as $field => $value) {
                $existing = $user->getAttribute($field);
                if ($existing !== null && $existing !== $value) {
                    return response()->json(['error' => 'key_conflict'], 409);
                }
            }

            $user->forceFill($identity);
            if ($user->isDirty()) {
                $user->save();
                AuditLog::record('identity.key.published', $user, ['fingerprint' => $fingerprint]);
            }

            return response()->json(['ok' => true]);
        });
    }
}
