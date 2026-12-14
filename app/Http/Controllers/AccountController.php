<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\PurgeUserAccount;
use App\Models\AuditLog;
use App\Models\DevicePairing;
use App\Models\User;
use App\Support\UserData\UserDataContributor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Self-service account: export all my data (GDPR portability), delete my account
 * (GDPR erasure) and revoke other active sessions.
 */
class AccountController extends Controller
{
    /** Stream a zip of the user's data (one JSON file per module). Data only, no blobs. */
    public function export(Request $request): StreamedResponse
    {
        $user = $this->requireUser($request);
        $sections = [];
        $contributors = config('user_data.contributors', []);
        foreach (is_array($contributors) ? $contributors : [] as $class) {
            if (! is_string($class)) {
                continue;
            }
            /** @var UserDataContributor $contributor */
            $contributor = app($class);
            $sections[$contributor->key()] = $contributor->export($user);
        }
        $sections['account'] = [
            'name' => $user->name,
            'email' => $user->email,
            'created_at' => $user->created_at?->toIso8601String(),
        ];

        $tmp = tempnam(sys_get_temp_dir(), 'llexport');
        $zip = new \ZipArchive;
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        foreach ($sections as $key => $data) {
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                $zip->close();
                @unlink($tmp);
                throw new \RuntimeException("Failed to encode export section {$key}: ".json_last_error_msg());
            }
            $zip->addFromString($key.'.json', $json);
        }
        $zip->close();

        $filename = 'ledgerline-export-'.now()->format('Ymd-His').'.zip';

        return response()->streamDownload(function () use ($tmp): void {
            readfile($tmp);
            @unlink($tmp);
        }, $filename, ['Content-Type' => 'application/zip']);
    }

    /** Emergency sign out from the remaining, trusted browser. */
    public function revokeOtherDevices(Request $request): RedirectResponse
    {
        $user = $this->requireUser($request);
        $request->validate(['current_password' => ['required', 'string', 'current_password:web']]);

        DB::transaction(function () use ($user, $request): void {
            // Serialize with pairing completion and reject a concurrent password change.
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless(hash_equals($current->getAuthPassword(), $user->getAuthPassword()), 409);
            $user->setRememberToken(Str::random(60));
            // Rehash the login password. AuthenticateSession rejects the old
            // fingerprint on the next request, including Redis and file sessions.
            Auth::logoutOtherDevices($request->string('current_password')->value());
            DevicePairing::query()->where('user_id', $user->id)
                ->whereIn('status', [DevicePairing::PENDING_SCAN, DevicePairing::PENDING_APPROVAL, DevicePairing::APPROVED])
                ->delete();
            $user->tokens()->delete();

            if (config('session.driver') === 'database') {
                $connection = config('session.connection') === null ? null : Config::string('session.connection');
                DB::connection($connection)->table(Config::string('session.table'))
                    ->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
            }
        });

        $request->session()->regenerate(true);
        AuditLog::record('account.other_devices_revoked', $user);

        return redirect()->route('profile.encryption')->with('status', __('account.devices_revoked'));
    }

    /** Revoke another active session (not the current one). */
    public function revokeSession(Request $request, string $id): RedirectResponse|JsonResponse
    {
        $user = $this->requireUser($request);
        // Exclude the caller's own web session (if any — a token API request has none).
        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;
        DB::table('sessions')
            ->where('id', $id)
            ->where('user_id', $user->id)
            ->when($currentSessionId !== null, fn ($q) => $q->where('id', '!=', $currentSessionId))
            ->delete();

        return $request->expectsJson()
            ? response()->json(['ok' => true])
            : back()->with('status', __('account.session_revoked'));
    }

    /** Permanently delete the account and all owned data. */
    public function destroy(Request $request, PurgeUserAccount $purge): RedirectResponse|JsonResponse
    {
        $user = $this->requireUser($request);
        $request->validate([
            'confirmation' => ['required', 'string', 'in:'.$user->email],
        ], ['confirmation.in' => __('account.delete_confirm_mismatch')]);

        // Capture the pre-purge identity: after the purge + logout, $request->user() is null.
        $deletedUser = $user;
        $deletedUserId = $user->id;

        $purge->handle($user);

        AuditLog::record('account.deleted', $deletedUser, [], $deletedUserId);

        // Token API request (no web session): revoke the presented token and answer JSON.
        if ($request->expectsJson() || ! $request->hasSession()) {
            $user->currentAccessToken()?->delete();

            return response()->json(['deleted' => true]);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', __('account.deleted'));
    }
}
