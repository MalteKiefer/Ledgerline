<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesIdentityPayload;
use Tests\TestCase;

/**
 * HTTP-level tests for PUT /vaults/keys (identity keypair publish).
 *
 * These are web routes protected by the `auth` middleware (session guard).
 * Uses actingAs() — no token required.
 */
class UserKeyApiTest extends TestCase
{
    use CreatesIdentityPayload;
    use RefreshDatabase;

    // -------------------------------------------------------------------------
    // PUT /vaults/keys — publish identity keypair
    // -------------------------------------------------------------------------

    public function test_user_can_publish_their_x25519_keypair(): void
    {
        $user = $this->signIn();
        $identity = $this->identityPayload();
        $this->putJson(route('user.keys.store'), $identity)->assertOk();
        $this->actingAs($user->refresh())->getJson(route('user.keys.show'))->assertExactJson($identity);
    }

    public function test_republishing_same_public_key_is_idempotent(): void
    {
        $user = $this->signIn();
        $identity = $this->identityPayload();
        $this->putJson(route('user.keys.store'), $identity)->assertOk();
        $this->putJson(route('user.keys.store'), $identity)->assertOk();
        $otherWrap = $this->identityPayload()['wrapped_secret_key'];
        $this->putJson(route('user.keys.store'), ['wrapped_secret_key' => $otherWrap] + $identity)->assertConflict();
        $this->actingAs($user->refresh())->getJson(route('user.keys.show'))->assertExactJson($identity);
    }

    public function test_publishing_different_public_key_returns_409(): void
    {
        $user = $this->signIn();
        $identity = $this->identityPayload();
        $this->putJson(route('user.keys.store'), $identity)->assertOk();
        $this->putJson(route('user.keys.store'), $this->identityPayload())->assertConflict();
        $this->actingAs($user->refresh())->getJson(route('user.keys.show'))->assertExactJson($identity);
    }

    public function test_rotating_only_the_mlkem_key_returns_409(): void
    {
        $user = $this->signIn();
        $ec = random_bytes(32);
        $identity = $this->identityPayload($ec);
        $this->putJson(route('user.keys.store'), $identity)->assertOk();
        $this->putJson(route('user.keys.store'), $this->identityPayload($ec))->assertConflict();
        $this->actingAs($user->refresh())->getJson(route('user.keys.show'))->assertExactJson($identity);
    }

    public function test_identity_requires_valid_wraps_and_the_combined_fingerprint(): void
    {
        $this->signIn();
        $identity = $this->identityPayload();
        foreach (['fingerprint' => str_repeat('0', 32), 'wrapped_secret_key' => 'raw', 'public_key' => 'bad', 'private_key' => 'raw'] as $name => $bad) {
            $this->putJson(route('user.keys.store'), [$name => $bad] + $identity)->assertUnprocessable();
        }
        $box = $identity['wrapped_secret_key'];
        foreach (['{"c":"raw",', '{"extra":"raw",'] as $prefix) {
            $this->putJson(route('user.keys.store'), ['wrapped_secret_key' => $prefix.substr($box, 1)] + $identity)
                ->assertUnprocessable();
        }
        $this->getJson(route('user.keys.show'))->assertJsonPath('public_key', null);
    }

    public function test_publishing_key_requires_authentication(): void
    {
        // Web routes redirect unauthenticated requests to login (302) rather
        // than returning 401 — this is the standard Laravel web middleware
        // behaviour even when the request has Accept: application/json.
        $response = $this->putJson(route('user.keys.store'), [
            'public_key' => 'pubkey-abc',
            'wrapped_secret_key' => 'wrapped-sk-abc',
            'fingerprint' => 'fp-abc',
        ]);

        // 302 redirect to login page.
        $response->assertRedirect();
    }

    public function test_publishing_key_requires_all_fields(): void
    {
        $this->signIn();

        $this->put(route('user.keys.store'), [])->assertUnprocessable();
    }

    // -------------------------------------------------------------------------
    // GET /vaults/keys — owner-scoping: never leaks another user's key material
    // -------------------------------------------------------------------------

    public function test_get_keys_returns_own_published_key_material(): void
    {
        $user = $this->signIn();
        $user->forceFill([
            'x25519_public_key' => 'pubkey-user1',
            'wrapped_x25519_secret_key' => 'wrapped-sk-user1',
            'public_key_fingerprint' => 'fp-user1',
        ])->save();

        $response = $this->getJson(route('user.keys.show'));

        $response->assertOk()
            ->assertJson([
                'public_key' => 'pubkey-user1',
                'wrapped_secret_key' => 'wrapped-sk-user1',
                'fingerprint' => 'fp-user1',
            ]);
    }

    public function test_get_keys_never_returns_another_users_key_material(): void
    {
        // Second user has published keys.
        $other = User::factory()->create();
        $other->forceFill([
            'x25519_public_key' => 'pubkey-other',
            'wrapped_x25519_secret_key' => 'wrapped-sk-other',
            'public_key_fingerprint' => 'fp-other',
        ])->save();

        // First user has their own keys.
        $user = $this->signIn();
        $user->forceFill([
            'x25519_public_key' => 'pubkey-user1',
            'wrapped_x25519_secret_key' => 'wrapped-sk-user1',
            'public_key_fingerprint' => 'fp-user1',
        ])->save();

        $response = $this->getJson(route('user.keys.show'));

        $response->assertOk();

        // Own keys are returned.
        $response->assertJson([
            'public_key' => 'pubkey-user1',
            'wrapped_secret_key' => 'wrapped-sk-user1',
            'fingerprint' => 'fp-user1',
        ]);

        // Other user's key material must not appear anywhere in the response.
        $body = $response->getContent();
        $this->assertIsString($body);
        $this->assertStringNotContainsString('pubkey-other', $body);
        $this->assertStringNotContainsString('wrapped-sk-other', $body);
        $this->assertStringNotContainsString('fp-other', $body);
    }

    public function test_get_keys_returns_nulls_when_no_identity_published(): void
    {
        // Second user has keys — must never bleed through to a different user.
        $other = User::factory()->create();
        $other->forceFill([
            'x25519_public_key' => 'pubkey-other',
            'wrapped_x25519_secret_key' => 'wrapped-sk-other',
            'public_key_fingerprint' => 'fp-other',
        ])->save();

        // Authenticated user has no published identity.
        $this->signIn();

        $response = $this->getJson(route('user.keys.show'));

        $response->assertOk()
            ->assertJson([
                'public_key' => null,
                'wrapped_secret_key' => null,
                'fingerprint' => null,
            ]);

        // Other user's key material must not appear.
        $body = $response->getContent();
        $this->assertIsString($body);
        $this->assertStringNotContainsString('pubkey-other', $body);
        $this->assertStringNotContainsString('wrapped-sk-other', $body);
    }
}
