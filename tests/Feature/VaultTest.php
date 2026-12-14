<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VaultTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string,mixed> */
    private function payload(bool $recovery = true): array
    {
        return [
            'salt' => base64_encode(str_repeat('c', 16)),
            'kdf_ops' => 3,
            'kdf_mem' => 67108864,
            'wrapped_vault_key' => base64_encode(str_repeat('d', 48)),
            'wrap_nonce' => base64_encode(str_repeat('b', 24)),
            'wrapped_vault_key_recovery' => $recovery ? base64_encode(str_repeat('c', 48)) : null,
            'recovery_nonce' => $recovery ? base64_encode(str_repeat('c', 24)) : null,
        ];
    }

    public function test_bulk_traffic_cannot_consume_the_vault_write_limit(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        // Gallery reads must not count towards key rotation.
        for ($i = 0; $i < 60; $i++) {
            $this->getJson(route('gallery.raw', ['blob' => 'b0d33644-f3bf-46d3-8989-54c965739e07']))->assertNotFound();
        }
        $this->postJson(route('vault.store'), $this->payload())->assertCreated();
        $this->putJson(route('vault.rotate'), $this->payload() + ['current_password' => 'password', 'expected_version' => 0])->assertOk();
        for ($i = 1; $i < 10; $i++) {
            $this->putJson(route('vault.rotate'), $this->payload() + ['current_password' => 'password', 'expected_version' => $i])->assertOk();
        }
        $this->putJson(route('vault.rotate'), $this->payload() + ['current_password' => 'password', 'expected_version' => 10])->assertTooManyRequests();
    }

    public function test_show_reports_unconfigured_then_configured(): void
    {
        $u = User::factory()->create();

        $this->actingAs($u)->getJson(route('vault.show'))
            ->assertOk()->assertJson(['configured' => false]);

        $this->actingAs($u)->postJson(route('vault.store'), $this->payload())
            ->assertCreated()->assertJson(['configured' => true]);

        $this->actingAs($u)->getJson(route('vault.show'))
            ->assertOk()->assertJson(['configured' => true, 'has_recovery' => true])
            ->assertJsonPath('wrapped_vault_key', base64_encode(str_repeat('d', 48)));
    }

    public function test_store_refuses_to_overwrite_existing_vault(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->postJson(route('vault.store'), $this->payload())->assertCreated();

        $this->actingAs($u)->postJson(route('vault.store'), $this->payload())->assertStatus(409);
    }

    public function test_rotate_rewraps_without_new_vault_row(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->postJson(route('vault.store'), $this->payload())->assertCreated();

        $this->actingAs($u)->putJson(route('vault.rotate'), [
            'current_password' => 'password',
            'expected_version' => 0,
            'salt' => base64_encode(str_repeat('b', 16)), 'kdf_ops' => 3, 'kdf_mem' => 67108864,
            'wrapped_vault_key' => base64_encode(str_repeat('b', 48)), 'wrap_nonce' => base64_encode(str_repeat('b', 24)),
        ])->assertOk()->assertJson(['configured' => true]);

        $this->assertSame(1, Vault::query()->where('user_id', $u->id)->count());
        $this->assertSame(base64_encode(str_repeat('b', 48)), Vault::query()->where('user_id', $u->id)->firstOrFail()->wrapped_vault_key);
    }

    public function test_rotate_without_a_vault_is_404(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->putJson(route('vault.rotate'), $this->payload(false) + ['current_password' => 'password', 'expected_version' => 0])->assertStatus(404);
    }

    public function test_show_exposes_the_version_and_rotate_bumps_it(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->postJson(route('vault.store'), $this->payload())->assertCreated();

        $this->actingAs($u)->getJson(route('vault.show'))->assertOk()->assertJson(['version' => 0]);
        $this->actingAs($u)->putJson(route('vault.rotate'), $this->payload(false) + ['current_password' => 'password', 'expected_version' => 0])->assertOk()->assertJson(['version' => 1]);
    }

    public function test_a_stale_expected_version_rotate_is_rejected_with_409(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->postJson(route('vault.store'), $this->payload())->assertCreated();

        // First rotate with the correct version → succeeds (version 0 → 1).
        $this->actingAs($u)->putJson(route('vault.rotate'), $this->payload(false) + ['current_password' => 'password', 'expected_version' => 0])
            ->assertOk()->assertJson(['version' => 1]);

        // A second rotate still on version 0 (stale) is refused — no clobber.
        $this->actingAs($u)->putJson(route('vault.rotate'), $this->payload(false) + ['current_password' => 'password', 'expected_version' => 0])
            ->assertStatus(409)->assertJson(['error' => 'version_conflict', 'version' => 1]);

        $this->assertSame(1, AuditLog::query()->where('user_id', $u->id)->where('action', 'vault.wrap_rotated')->count());
    }

    public function test_a_vault_is_per_user_isolated(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->actingAs($a)->postJson(route('vault.store'), $this->payload())->assertCreated();

        // B has no vault of their own and never sees A's ciphertext.
        $this->actingAs($b)->getJson(route('vault.show'))->assertOk()->assertJson(['configured' => false]);
        // B can set up their own independently.
        $this->actingAs($b)->postJson(route('vault.store'), $this->payload())->assertCreated();
        $this->assertSame(2, Vault::query()->count());
    }

    public function test_rotate_without_recovery_fields_preserves_the_existing_recovery_wrap(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->postJson(route('vault.store'), $this->payload())->assertCreated();
        $this->actingAs($u)->getJson(route('vault.show'))->assertJson(['has_recovery' => true]);

        // A native/API client rotating the passphrase WITHOUT resending the recovery
        // wrap must NOT destroy the stored one (the only offline recovery path).
        $this->actingAs($u)->putJson(route('vault.rotate'), $this->payload(false) + ['current_password' => 'password', 'expected_version' => 0])->assertOk();

        $this->actingAs($u)->getJson(route('vault.show'))
            ->assertOk()
            ->assertJson(['has_recovery' => true])
            ->assertJsonPath('wrapped_vault_key_recovery', base64_encode(str_repeat('c', 48)));
    }

    public function test_rotate_with_recovery_fields_replaces_the_wrap(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->postJson(route('vault.store'), $this->payload())->assertCreated();

        $this->actingAs($u)->putJson(route('vault.rotate'), array_merge($this->payload(true), [
            'current_password' => 'password',
            'expected_version' => 0,
            'wrapped_vault_key_recovery' => base64_encode(str_repeat('b', 48)),
            'recovery_nonce' => base64_encode(str_repeat('b', 24)),
        ]))->assertOk();

        $this->actingAs($u)->getJson(route('vault.show'))
            ->assertJsonPath('wrapped_vault_key_recovery', base64_encode(str_repeat('b', 48)));
    }

    public function test_invalid_parameters_and_blind_rotations_are_rejected(): void
    {
        $this->signIn();
        foreach (['salt' => 'a', 'wrapped_vault_key' => 'raw', 'wrap_nonce' => 'bad', 'kdf_mem' => 268435457, 'kdf_ops' => 5, 'passphrase' => 'raw'] as $name => $bad) {
            $this->postJson(route('vault.store'), [$name => $bad] + $this->payload())->assertUnprocessable();
        }
        $this->postJson(route('vault.store'), $this->payload())->assertCreated();
        $this->putJson(route('vault.rotate'), $this->payload() + ['current_password' => 'password'])->assertUnprocessable();
        $this->getJson(route('vault.show'))->assertJsonPath('version', 0);
    }

    public function test_navigation_renders_one_unlock_panel_on_mail_and_profile_pages(): void
    {
        $this->signIn();
        foreach (['mail.index', 'profile.encryption'] as $name) {
            $html = $this->get(route($name))->assertOk()->getContent();
            $this->assertIsString($html);
            $this->assertSame(1, substr_count($html, '@vault-panel.window'));
        }
    }
}
