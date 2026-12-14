<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DevicePairing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DeviceLossTest extends TestCase
{
    use RefreshDatabase;

    public function test_sign_out_preserves_current_browser_and_invalidates_old_session_fingerprint(): void
    {
        $owner = User::factory()->create();
        $remember = $owner->getRememberToken();
        Auth::login($owner);
        $old = session('password_hash_web');
        $this->assertNotEmpty($old);

        $this->delete(route('account.devices.revoke-others'), ['current_password' => 'password'])
            ->assertRedirect(route('profile.encryption'))->assertSessionHas('status');

        $owner->refresh();
        $this->assertTrue(Hash::check('password', $owner->getAuthPassword()));
        $this->assertNotSame($remember, $owner->getRememberToken());
        $this->assertNotSame($old, session('password_hash_web'));
        $this->get(route('profile.encryption'))->assertOk();
        $this->assertDatabaseHas('audit_logs', ['user_id' => $owner->id, 'action' => 'account.other_devices_revoked']);

        // A separate browser still has the password fingerprint from before the reset.
        $this->withSession(['password_hash_web' => $old])->getJson(route('vault.show'))->assertUnauthorized();
    }

    public function test_rejects_an_incorrect_account_password_without_mutating_access(): void
    {
        $owner = User::factory()->create();
        $token = $owner->createToken('phone')->accessToken;
        $pairing = DevicePairing::factory()->create(['user_id' => $owner->id]);

        $this->actingAs($owner)->deleteJson(route('account.devices.revoke-others'), ['current_password' => 'wrong'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');

        $this->assertModelExists($token);
        $this->assertModelExists($pairing);
        $this->assertSame($owner->getAuthPassword(), $owner->fresh()->getAuthPassword());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'account.other_devices_revoked']);
    }

    public function test_only_owner_sessions_tokens_and_pending_or_approved_pairings_are_removed(): void
    {
        config(['session.driver' => 'database']);
        $owner = User::factory()->create();
        $other = User::factory()->create();
        foreach ([$owner, $other] as $user) {
            DB::table('sessions')->insert(['id' => 'browser-'.$user->id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
            $user->createToken('phone');
            foreach ([DevicePairing::PENDING_SCAN, DevicePairing::PENDING_APPROVAL, DevicePairing::APPROVED] as $status) {
                DevicePairing::factory()->create(['user_id' => $user->id, 'status' => $status]);
            }
        }

        $this->actingAs($owner)->delete(route('account.devices.revoke-others'), ['current_password' => 'password'])
            ->assertRedirect(route('profile.encryption'));

        $this->assertDatabaseMissing('sessions', ['id' => 'browser-'.$owner->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'browser-'.$other->id]);
        $this->assertSame(0, $owner->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
        $this->assertSame(0, DevicePairing::where('user_id', $owner->id)->count());
        $this->assertSame(3, DevicePairing::where('user_id', $other->id)->count());
    }
}
