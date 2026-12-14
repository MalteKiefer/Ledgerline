<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PasswordApiEnrichmentTest extends TestCase
{
    use RefreshDatabase;

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** Return Authorization header for a device-scoped bearer token. */
    private function bearer(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('device', ['device'])->plainTextToken];
    }

    /** Return Authorization header for a token with a non-device ability. */
    private function bearerWithAbility(User $user, string $ability): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('other', [$ability])->plainTextToken];
    }

    // =========================================================================
    // GET /api/v1/passwords/icon
    // =========================================================================

    public function test_icon_unauthenticated_returns_401(): void
    {
        $response = $this->getJson('/api/v1/passwords/icon');

        $response->assertUnauthorized();
    }

    public function test_icon_wrong_ability_returns_403(): void
    {
        $user = User::factory()->create();

        $response = $this->getJson('/api/v1/passwords/icon', $this->bearerWithAbility($user, 'read-only'));

        $response->assertForbidden();
    }

    public function test_device_icon_lookup_is_disabled(): void
    {
        $this->getJson('/api/v1/passwords/icon?domain=private.example.com', $this->bearer(User::factory()->create()))
            ->assertGone()->assertExactJson(['error' => 'client_processing_required']);
    }

    // =========================================================================
    // GET /api/v1/passwords/breach
    // =========================================================================

    public function test_breach_unauthenticated_returns_401(): void
    {
        $response = $this->getJson('/api/v1/passwords/breach');

        $response->assertUnauthorized();
    }

    public function test_breach_wrong_ability_returns_403(): void
    {
        $user = User::factory()->create();

        $response = $this->getJson('/api/v1/passwords/breach', $this->bearerWithAbility($user, 'read-only'));

        $response->assertForbidden();
    }

    public function test_device_breach_lookup_is_disabled(): void
    {
        $this->getJson('/api/v1/passwords/breach?prefix=ABCDE', $this->bearer(User::factory()->create()))
            ->assertGone()->assertExactJson(['error' => 'client_processing_required']);
    }

    // =========================================================================
    // GET /api/v1/passwords/tfa-directory  (TwoFactorDirectoryController@index)
    // =========================================================================

    public function test_tfa_directory_unauthenticated_returns_401(): void
    {
        $response = $this->getJson('/api/v1/passwords/tfa-directory');

        $response->assertUnauthorized();
    }

    public function test_tfa_directory_wrong_ability_returns_403(): void
    {
        $user = User::factory()->create();

        $response = $this->getJson('/api/v1/passwords/tfa-directory', $this->bearerWithAbility($user, 'read-only'));

        $response->assertForbidden();
    }

    public function test_tfa_directory_returns_entries_shape(): void
    {
        // The controller wraps its result in a 24h server-side cache. On first call
        // in test the upstream fetch fails (no network) → Cache::remember returns []
        // → {entries: {}} is still a valid 200 with the expected JSON key.
        $user = User::factory()->create();

        $response = $this->getJson('/api/v1/passwords/tfa-directory', $this->bearer($user));

        $response->assertOk();
        $response->assertJsonStructure(['entries']);
    }
}
