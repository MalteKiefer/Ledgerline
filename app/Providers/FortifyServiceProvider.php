<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Http\Controllers\PasswordLinkController;
use App\Models\AppSettings;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\NewPasswordController;

/**
 * Wires Laravel Fortify (first-party auth) to our own iOS-styled Blade views and
 * rate limiters. Fortify owns the security-critical flows (login, password reset,
 * email verification, TOTP two-factor + recovery codes); we only supply views,
 * action customisations and limiters. Login is independent of the ZK vault
 * passphrase — it authenticates the session, nothing more.
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config(['fortify.paths.password.reset' => '/reset-password']);
        $this->app->bind(NewPasswordController::class, PasswordLinkController::class);
    }

    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        // Views (all under resources/views/auth, iOS-styled).
        Fortify::loginView(fn () => view('auth.login'));
        Fortify::requestPasswordResetLinkView(fn () => view('auth.forgot-password'));
        Fortify::resetPasswordView(fn () => view('auth.reset-password'));
        ResetPassword::createUrlUsing(static function (mixed $user, string $token): string {
            if (! $user instanceof User) {
                throw new \InvalidArgumentException('Invalid reset recipient');
            }

            return route('password.reset').'#'.http_build_query([
                'token' => $token, 'email' => $user->getEmailForPasswordReset(),
            ], '', '&', PHP_QUERY_RFC3986);
        });
        Fortify::verifyEmailView(fn () => view('auth.verify-email'));
        Fortify::twoFactorChallengeView(fn () => view('auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => view('auth.confirm-password'));

        // Self-registration is gated by a workspace toggle (an admin creates users
        // by default). When off, the register page redirects to login; the POST is
        // also blocked in CreateNewUser (defence in depth).
        Fortify::registerView(fn () => self::registrationOpen() ? view('auth.register') : redirect()->route('login'));

        RateLimiter::for('login', function (Request $request): Limit {
            $email = $request->string(Fortify::username())->lower()->value();

            return Limit::perMinute(5)->by(Str::transliterate($email.'|'.$request->ip()));
        });

        RateLimiter::for('confirm-password', function (Request $request): Limit {
            $id = $request->user()?->getAuthIdentifier();

            return Limit::perMinute(6)->by(is_scalar($id) ? (string) $id : $request->ip());
        });

        RateLimiter::for('two-factor', function (Request $request): Limit {
            $id = $request->session()->get('login.id');

            return Limit::perMinute(5)->by(is_scalar($id) ? (string) $id : (string) $request->ip());
        });
    }

    /** Whether self-service registration is currently enabled workspace-wide. */
    public static function registrationOpen(): bool
    {
        return (bool) AppSettings::current()->allow_registration;
    }
}
