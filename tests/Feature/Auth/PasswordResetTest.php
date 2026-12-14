<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_forgot_password_screen_renders(): void
    {
        $this->get(route('password.request'))->assertOk();
    }

    public function test_a_reset_link_is_emailed(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $url = $notification->toMail($user)->actionUrl;
            $this->assertSame('/reset-password', parse_url($url, PHP_URL_PATH));
            $this->assertNull(parse_url($url, PHP_URL_QUERY));
            parse_str(parse_url($url, PHP_URL_FRAGMENT), $fields);
            $this->assertSame(['token' => $notification->token, 'email' => $user->email], $fields);
            $this->get(route('password.reset'))->assertOk()->assertDontSee($user->email)->assertDontSee($notification->token);
            $this->postJson(route('password.check'), ['token' => str_repeat('0', 64)] + $fields)
                ->assertUnprocessable()->assertDontSee($user->email);
            $this->postJson(route('password.check'), $fields)->assertOk()->assertJson(['email' => $user->email]);
            $this->postJson(route('password.update'), ['password' => 'tiny', 'password_confirmation' => 'tiny'] + $fields)
                ->assertUnprocessable()->assertJsonValidationErrors('password');
            $payload = ['password' => 'a-long-new-password', 'password_confirmation' => 'a-long-new-password'] + $fields;
            $this->postJson(route('password.update').'?token='.$fields['token'], $payload)->assertBadRequest();
            $this->postJson(route('password.update'), $payload)->assertOk()->assertSessionHas('status');
            $this->postJson(route('password.update'), $payload)->assertUnprocessable();

            return true;
        });
    }

    public function test_a_user_can_reset_their_password_with_a_valid_token(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'a-brand-new-passphrase',
                'password_confirmation' => 'a-brand-new-passphrase',
            ])->assertSessionHasNoErrors();

            return true;
        });

        $this->assertTrue(Hash::check('a-brand-new-passphrase', (string) $user->refresh()->password));
    }

    public function test_reset_enforces_the_twelve_character_floor(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'short',
                'password_confirmation' => 'short',
            ])->assertSessionHasErrors('password');

            return true;
        });
    }
}
