<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ModuleStore;
use App\Models\StoreHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AccountTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_snapshot_is_owner_scoped_and_contains_retained_versions(): void
    {
        $owner = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        ModuleStore::create(['user_id' => $owner->id, 'module' => 'todos', 'version' => 2, 'ciphertext' => self::sealed('current')]);
        ModuleStore::create(['user_id' => $other->id, 'module' => 'notes', 'version' => 1, 'ciphertext' => self::sealed('private')]);
        StoreHistory::create(['user_id' => $owner->id, 'module' => 'store:todos', 'version' => 1, 'ciphertext' => self::sealed('retained'), 'created_at' => now()]);
        StoreHistory::create(['user_id' => $owner->id, 'module' => 'store:todos', 'version' => 2, 'ciphertext' => self::sealed('current'), 'created_at' => now()]);

        $this->actingAs($owner)->getJson(route('account.transfer.snapshot'))
            ->assertOk()
            ->assertJsonPath('roots.store:todos.version', 2)
            ->assertJsonPath('history.store:todos.0.ciphertext', self::sealed('retained'))
            ->assertJsonCount(1, 'roots')
            ->assertJsonCount(1, 'history.store:todos');
    }

    public function test_publish_requires_password_and_preserves_a_retained_root_in_an_empty_vault(): void
    {
        $owner = $this->setUpVault();
        $this->postJson(route('account.transfer.receive'), array_replace($this->transfer(), ['current_password' => 'incorrect']))
            ->assertUnprocessable();
        $this->assertDatabaseCount('module_stores', 0);

        $this->postJson(route('account.transfer.receive'), $this->transfer())
            ->assertOk()->assertJson(['stores' => 1, 'mail' => 0]);
        $this->assertDatabaseHas('module_stores', ['user_id' => $owner->id, 'module' => 'todos', 'version' => 2]);
        $this->assertDatabaseHas('store_history', ['user_id' => $owner->id, 'module' => 'store:todos', 'version' => 1]);
        $this->assertDatabaseHas('store_history', ['user_id' => $owner->id, 'module' => 'store:todos', 'version' => 2]);

        $this->postJson(route('account.transfer.receive'), $this->transfer())->assertConflict();
    }

    public function test_publish_is_atomic_on_invalid_history_or_blob_ownership(): void
    {
        $this->setUpVault();
        $transfer = $this->transfer();
        $transfer['roots'][] = [
            'store' => 'store:calendar', 'version' => 1, 'ciphertext' => self::sealed('new calendar'),
            'history' => [['version' => 1, 'ciphertext' => self::sealed('duplicate version'), 'saved_at' => null]],
        ];
        $this->postJson(route('account.transfer.receive'), $transfer)->assertUnprocessable();
        $this->assertDatabaseCount('module_stores', 0);
        $this->assertDatabaseCount('store_history', 0);

        $other = User::factory()->admin()->create();
        $blob = (string) Str::uuid();
        $this->app['db']->table('file_blobs')->insert(['user_id' => $other->id, 'blob' => $blob, 'size' => 300, 'created_at' => now()]);
        $this->postJson(route('account.transfer.receive'), array_replace($this->transfer(), ['refs' => [['module' => 'files', 'ids' => [$blob]]]]))
            ->assertUnprocessable();
        $this->assertDatabaseCount('module_stores', 0);
        $this->assertDatabaseCount('store_history', 0);
    }

    private function setUpVault(): User
    {
        $owner = User::factory()->admin()->create();
        $this->actingAs($owner)->postJson(route('vault.store'), [
            'salt' => base64_encode(str_repeat('s', 16)), 'kdf_ops' => 3, 'kdf_mem' => 67108864,
            'wrapped_vault_key' => base64_encode(str_repeat('w', 48)), 'wrap_nonce' => base64_encode(str_repeat('n', 24)),
            'wrapped_vault_key_recovery' => base64_encode(str_repeat('r', 48)), 'recovery_nonce' => base64_encode(str_repeat('r', 24)),
        ])->assertCreated();

        return $owner;
    }

    /** @return array<string, mixed> */
    private function transfer(): array
    {
        return [
            'current_password' => 'password',
            'roots' => [[
                'store' => 'store:todos', 'version' => 2, 'ciphertext' => self::sealed('new root'),
                'history' => [['version' => 1, 'ciphertext' => self::sealed('old root'), 'saved_at' => '2026-01-01T04:00:00Z']],
            ]],
            'refs' => [],
            'mail' => [],
        ];
    }
}
