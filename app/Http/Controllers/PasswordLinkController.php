<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\PasswordResetResponse;
use Laravel\Fortify\Http\Controllers\NewPasswordController;

final class PasswordLinkController extends NewPasswordController
{
    public function check(Request $request): JsonResponse
    {
        $this->validateLink($request);
        $user = User::where('email', $request->string('email')->lower()->value())->first();
        if ($user === null || ! Password::tokenExists($user, $request->string('token')->value())) {
            throw ValidationException::withMessages(['token' => __('auth_ui.invite_invalid')]);
        }

        return response()->json(['email' => $user->email])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): Responsable
    {
        $this->validateLink($request);

        // Hold the token lock across Fortify's validation, password change and token deletion.
        $response = DB::transaction(function () use ($request): Responsable {
            DB::table(config()->string('auth.passwords.users.table'))
                ->where('email', $request->string('email')->lower()->value())->lockForUpdate()->first();

            return parent::store($request);
        });
        if ($request->wantsJson() && $response instanceof PasswordResetResponse) {
            $request->session()->flash('status', __('passwords.reset'));
        }

        return $response;
    }

    private function validateLink(Request $request): void
    {
        abort_if($request->query->count() !== 0, 400);
        $request->validate(['email' => 'required|string|email|max:255', 'token' => 'required|string|size:64']);
    }
}
