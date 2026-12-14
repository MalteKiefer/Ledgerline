<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AppSettings;
use App\Models\AuditLog;
use App\Models\InviteLink;
use App\Models\User;
use App\Notifications\InviteLinkNotification;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Mail-independent invite / password-reset links. An admin generates a link (chosen
 * validity) that can be copied and handed over directly, or emailed. Consuming the
 * link lets the user set a password — guarded by a hashed, single-use, expiring token.
 */
class InviteLinkController extends Controller
{
    /** Admin generates a link for a user (copy-paste, and optionally email it). */
    public function create(Request $request, User $user): RedirectResponse
    {
        $request->validate([
            'purpose' => ['sometimes', 'in:invite,reset'],
            'ttl_hours' => ['required', 'integer', 'in:'.implode(',', InviteLink::TTL_HOURS)],
            'send' => ['nullable', 'boolean'],
        ]);

        $token = InviteLink::newToken();
        $link = new InviteLink;
        $link->forceFill([
            'user_id' => $user->id,
            'token_hash' => InviteLink::hashToken($token),
            'expires_at' => now()->addHours($request->integer('ttl_hours')),
            'created_by' => $this->requireUser($request)->id,
        ])->save();

        $url = route('invite.show', $link).'#token='.rawurlencode($token);

        AuditLog::record('user.invite_link_created', null, [
            'user_id' => $user->id,
            'ttl_hours' => $request->integer('ttl_hours'),
            'emailed' => $request->boolean('send') && AppSettings::current()->mail_enabled,
        ]);

        $sent = false;
        if ($request->boolean('send') && AppSettings::current()->mail_enabled) {
            $user->notify(new InviteLinkNotification($url, $link->expires_at, $this->requireUser($request)->name, $request->input('purpose', $user->last_login_at ? 'reset' : 'invite') === 'reset'));
            $sent = true;
        }

        // Flash once for copying. Only the digest belongs in the invitation row.
        return back()->with('invite_url', $url)->with('invite_sent', $sent);
    }

    public function show(string $invite): View
    {
        return view('auth.invite', compact('invite'));
    }

    public function check(Request $request, InviteLink $invite): JsonResponse
    {
        $user = $this->recipient($request, $invite);

        return response()->json(['subtitle' => __('auth_ui.invite_subtitle', ['email' => $user->email])])
            ->header('Cache-Control', 'private, no-store');
    }

    private function recipient(Request $request, InviteLink $link): User
    {
        $token = $request->post('token');
        if (! is_string($token) || ! $link->matches($token) || ! $link->isValid() || $link->user === null) {
            throw ValidationException::withMessages(['token' => __('auth_ui.invite_invalid')]);
        }

        return $link->user;
    }

    public function store(Request $request, string $invite): JsonResponse|RedirectResponse
    {
        $request->validate(['password' => ['required', 'string', 'min:12', 'confirmed']]);

        $user = DB::transaction(function () use ($request, $invite): User {
            $link = InviteLink::whereKey($invite)->lockForUpdate()->firstOrFail();
            $user = $this->recipient($request, $link);
            $user->forceFill([
                'password' => Hash::make($request->string('password')->value()),
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();
            $link->forceFill(['used_at' => now()])->save();
            AuditLog::record('user.invite_link_used', null, ['user_id' => $user->id]);

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return $request->expectsJson() ? response()->json(['ok' => true]) : redirect()->route('dashboard');
    }
}
