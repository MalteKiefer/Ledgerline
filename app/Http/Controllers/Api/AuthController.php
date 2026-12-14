<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FileBlob;
use App\Models\GalleryBlob;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Auth\Pairing;
use App\Support\DeviceAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Mobile auth: the app never does OIDC. It scans a QR from the web profile,
 * claims the one-time code here, and — once the owner approves the device in the
 * web UI — collects a first-party Sanctum bearer exactly once. Thereafter the
 * bearer authenticates the /api/v1 data endpoints. Everything stays zero-
 * knowledge: the token proves identity only and never unlocks a vault.
 */
class AuthController extends Controller
{
    /** App claims a scanned code (public). Moves the pairing to pending-approval. */
    public function pair(Request $request, Pairing $pairing): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:60'],
        ]);

        $pairing->claim($request->string('code')->value(), $request->string('device_name')->value());

        return response()->json(['status' => 'pending']);
    }

    /** App polls with the code (public). Returns the token once the owner approves. */
    public function collect(Request $request, Pairing $pairing): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string'],
            // Non-secret client-correlation fields (all optional).
            'install_id' => ['nullable', 'string', 'max:64'],
            'app_version' => ['nullable', 'string', 'max:32'],
            'os_version' => ['nullable', 'string', 'max:32'],
        ]);

        $result = $pairing->collect($request->string('code')->value(), $request->ip(), [
            'install_id' => $request->string('install_id')->value() ?: null,
            'app_version' => $request->string('app_version')->value() ?: null,
            'os_version' => $request->string('os_version')->value() ?: null,
        ]);
        if ($result['status'] !== 'approved') {
            return response()->json(['status' => 'pending']);
        }

        return response()->json([
            'status' => 'approved',
            'token' => $result['token'],
            'user' => $this->userPayload($result['user']),
        ]);
    }

    /** The authenticated user + storage usage (bearer). */
    public function me(Request $request): JsonResponse
    {
        if ($this->wipeRequested($request)) {
            return response()->json(['wipe' => true])->header('Cache-Control', 'no-store');
        }

        $user = $this->requireUser($request);

        return response()->json([
            'user' => $this->userPayload($user),
            'usage' => [
                'files' => (int) FileBlob::query()->where('user_id', $user->id)->sum('size'),
                'gallery' => (int) GalleryBlob::query()->where('user_id', $user->id)->sum('size'),
                // Combined storage limit in bytes (files + gallery), or null when
                // unlimited. Null if EITHER dimension is unlimited (0) — the pool has
                // no finite cap then. Lets a client render a used/limit ring.
                'quota' => $this->combinedQuotaBytes($user),
            ],
            'wipe' => false,
        ]);
    }

    /**
     * The user's total storage limit in bytes (effective files quota + gallery
     * quota), or null when unlimited. If either dimension is unlimited (0), the
     * combined pool is unbounded → null.
     */
    private function combinedQuotaBytes(User $user): ?int
    {
        $files = $user->effectiveFilesQuotaMb();
        $gallery = $user->effectiveGalleryQuotaMb();
        if ($files <= 0 || $gallery <= 0) {
            return null;
        }

        return ($files + $gallery) * 1024 * 1024;
    }

    /** Whether the presented token has been flagged for a remote wipe. */
    private function wipeRequested(Request $request): bool
    {
        $token = $this->requireUser($request)->currentAccessToken();

        return $token instanceof PersonalAccessToken && $token->wipe_requested_at !== null;
    }

    /**
     * Sync-activity heartbeat from a CLI client: record whether it is currently
     * syncing (and a short human detail) so the web can show live activity.
     * Returns the wipe flag so any heartbeat also delivers the kill switch.
     */
    public function heartbeat(Request $request): JsonResponse
    {
        if ($this->wipeRequested($request)) {
            return response()->json(['wipe' => true])->header('Cache-Control', 'no-store');
        }

        $request->validate([
            'state' => ['required', 'in:idle,syncing'],
            'detail' => ['nullable', 'string', 'max:160'],
        ]);

        $token = $this->requireUser($request)->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return response()->json(['wipe' => false]);
        }
        $detail = $request->input('detail');
        $token->forceFill([
            'sync_state' => $request->string('state')->value(),
            'sync_detail' => is_string($detail) ? $detail : null,
            'sync_reported_at' => now(),
        ])->save();

        return response()->json(['wipe' => false]);
    }

    /** Revoke the presented bearer (log the device out). */
    public function destroy(Request $request): JsonResponse
    {
        $token = $this->requireUser($request)->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            DeviceAudit::record($token, 'device.revoked', ['reason' => 'logout', 'via' => 'api']);
        }
        $token->delete();

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'locale' => $user->locale,
            // Derived from the first-party role (admin → ['admin'], else []); keeps
            // the historical mobile contract stable without a separate 'role' field.
            'groups' => $user->effectiveGroups(),
            // The application modules this account may use (per-user/per-group toggles).
            // A native client should hide the tabs for modules NOT listed here; the API
            // also enforces it (disabled module store endpoints return 403).
            'modules' => $user->allowedModules(),
            // Non-secret display preferences (units + 12/24h clock). Mobile applies
            // these to its own rendering; set via POST /api/v1/preferences.
            'preferences' => UserSetting::for((int) $user->id)->displayPrefs(),
            // Current UI theme (settable via POST /api/v1/theme) so a client can
            // read back what it set. light|dark|system.
            'theme' => (string) (UserSetting::for((int) $user->id)->theme ?? 'system'),
        ];
    }
}
