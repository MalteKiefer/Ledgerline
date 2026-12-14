<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Vault;
use App\Support\KeyMaterial;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Stores a user's zero-knowledge encryption vault. Every value handled here is
 * opaque ciphertext or a public KDF parameter — the passphrase, recovery code
 * and vault key exist only in the browser and are never sent to the server.
 * Scoped per user: a caller only ever sees or writes their own vault row.
 */
class VaultController extends Controller
{
    /**
     * Whether the caller's vault is set up, and the material the browser needs
     * to derive and unwrap the vault key after the user types the passphrase.
     */
    public function show(): JsonResponse
    {
        $vault = Vault::current();

        if ($vault === null) {
            return response()->json(['configured' => false]);
        }

        return response()->json([
            'configured' => true,
            // Optimistic-concurrency version — the client echoes it as
            // expected_version on rotate so a stale passphrase change is rejected.
            'version' => (int) $vault->version,
            'salt' => $vault->salt,
            'kdf_ops' => $vault->kdf_ops,
            'kdf_mem' => $vault->kdf_mem,
            'wrapped_vault_key' => $vault->wrapped_vault_key,
            'wrap_nonce' => $vault->wrap_nonce,
            'has_recovery' => $vault->wrapped_vault_key_recovery !== null,
            // Ciphertext of the recovery wrap — safe to expose; only the offline
            // recovery code can open it.
            'wrapped_vault_key_recovery' => $vault->wrapped_vault_key_recovery,
            'recovery_nonce' => $vault->recovery_nonce,
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * First-time setup: persist the wrapped vault key and KDF parameters for the
     * caller. Refuses to overwrite an existing vault (that is a passphrase change
     * → rotate).
     */
    public function store(Request $request): JsonResponse
    {
        if (Vault::current() !== null) {
            return response()->json(['message' => __('vault.already_configured')], 409);
        }

        $vault = new Vault($this->rules($request, withRecovery: true));
        $vault->user_id = (int) $this->requireUser($request)->id; // stamped server-side, unfakeable
        try {
            $vault->save();
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => __('vault.already_configured')], 409);
        }

        return response()->json(['configured' => true], 201);
    }

    /**
     * Passphrase (or recovery) change: re-wrap the same vault key under a new
     * passphrase-derived key. The vault key itself is unchanged, so files need
     * no re-encryption.
     */
    public function rotate(Request $request): JsonResponse
    {
        $vault = Vault::current();

        if ($vault === null) {
            return response()->json(['message' => __('vault.not_configured')], 404);
        }

        $data = $this->rules($request, withRecovery: $request->filled('wrapped_vault_key_recovery'));

        // Never DESTROY an existing recovery wrap: if the client omits the recovery
        // fields on rotate, PRESERVE the stored ciphertext rather than forceFill-ing
        // it to null. Nulling it would silently brick the only offline recovery path
        // (the web client always resends it, but a native/API client that rotates the
        // passphrase without a fresh recovery wrap must not lose the existing one).
        if (! $request->filled('wrapped_vault_key_recovery')) {
            unset($data['wrapped_vault_key_recovery'], $data['recovery_nonce']);
        }

        $expected = $request->integer('expected_version');
        $next = DB::transaction(function () use ($vault, $data, $expected): ?int {
            $row = Vault::query()->whereKey($vault->getKey())->lockForUpdate()->first();
            if ($row === null || (int) $row->version !== $expected) {
                return null;
            }
            $row->forceFill($data + ['version' => $expected + 1])->save();

            return $expected + 1;
        });
        if ($next === null) {
            return response()->json(['error' => 'version_conflict', 'version' => (int) ($vault->fresh()?->version ?? 0)], 409);
        }

        AuditLog::record('vault.wrap_rotated', $vault);

        return response()->json(['configured' => true, 'version' => $next]);
    }

    /**
     * @return array<string, string|int|null>
     */
    private function rules(Request $request, bool $withRecovery): array
    {
        $fields = ['salt' => 16, 'wrapped_vault_key' => 48, 'wrap_nonce' => 24];
        if ($withRecovery || $request->filled('recovery_nonce')) {
            $fields += ['wrapped_vault_key_recovery' => 48, 'recovery_nonce' => 24];
        }
        foreach ($fields as $field => $bytes) {
            abort_if(KeyMaterial::decode($request->input($field), $bytes) === null, 422);
        }

        $allowed = ['salt', 'wrapped_vault_key', 'wrap_nonce', 'kdf_ops', 'kdf_mem', 'wrapped_vault_key_recovery', 'recovery_nonce', 'expected_version'];
        abort_if(array_diff(array_keys($request->all()), $allowed) !== [], 422);
        $ops = $request->input('kdf_ops');
        $mem = $request->input('kdf_mem');
        abort_unless(is_int($ops) && $ops >= 3 && $ops <= 4 && is_int($mem) && $mem >= 67108864 && $mem <= 268435456, 422);
        if ($request->isMethod('put')) {
            $version = $request->input('expected_version');
            abort_unless(is_int($version) && $version >= 0, 422);
        }

        // The rules above guarantee runtime types; read each field through a typed
        // accessor. Recovery fields are nullable when $withRecovery is false, so
        // preserve null (rather than the empty-string coercion of string()->value()).
        return [
            'salt' => $request->string('salt')->value(),
            'kdf_ops' => $request->integer('kdf_ops'),
            'kdf_mem' => $request->integer('kdf_mem'),
            'wrapped_vault_key' => $request->string('wrapped_vault_key')->value(),
            'wrap_nonce' => $request->string('wrap_nonce')->value(),
            'wrapped_vault_key_recovery' => $request->filled('wrapped_vault_key_recovery')
                ? $request->string('wrapped_vault_key_recovery')->value()
                : null,
            'recovery_nonce' => $request->filled('recovery_nonce')
                ? $request->string('recovery_nonce')->value()
                : null,
        ];
    }
}
