<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ModuleStore;
use App\Models\StoreHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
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
        $this->postJson(route('account.transfer.begin'), ['current_password' => 'incorrect'])->assertUnprocessable();
        $this->assertDatabaseCount('account_transfer_runs', 0);
        $run = $this->begin();
        $this->getJson(route('account.transfer.status', $run))->assertJsonPath('state', 'pending');

        $this->postJson(route('account.transfer.receive', $run), $this->transfer())
            ->assertOk()->assertJson(['stores' => 1, 'mail' => 0]);
        $this->assertDatabaseHas('module_stores', ['user_id' => $owner->id, 'module' => 'todos', 'version' => 2]);
        $this->assertDatabaseHas('store_history', ['user_id' => $owner->id, 'module' => 'store:todos', 'version' => 1]);
        $this->assertDatabaseHas('store_history', ['user_id' => $owner->id, 'module' => 'store:todos', 'version' => 2]);

        $this->getJson(route('account.transfer.status', $run))->assertJson(['state' => 'completed', 'stores' => 1]);
        $this->postJson(route('account.transfer.receive', $run), $this->transfer())->assertOk();
        $this->assertDatabaseCount('module_stores', 1);
        $this->postJson(route('account.transfer.begin'), ['current_password' => 'password'])->assertConflict();
    }

    public function test_publish_is_atomic_on_invalid_history_or_blob_ownership(): void
    {
        $this->setUpVault();
        $run = $this->begin();
        $transfer = $this->transfer();
        $transfer['roots'][] = [
            'store' => 'store:calendar', 'version' => 1, 'ciphertext' => self::sealed('new calendar'),
            'refs' => [],
            'history' => [['version' => 1, 'ciphertext' => self::sealed('duplicate version'), 'saved_at' => null, 'refs' => []]],
        ];
        $this->postJson(route('account.transfer.receive', $run), $transfer)->assertUnprocessable();
        $this->assertDatabaseCount('module_stores', 0);
        $this->assertDatabaseCount('store_history', 0);

        $other = User::factory()->admin()->create();
        $blob = (string) Str::uuid();
        $this->app['db']->table('file_blobs')->insert(['user_id' => $other->id, 'blob' => $blob, 'size' => 300, 'created_at' => now()]);
        $this->postJson(route('account.transfer.receive', $run), array_replace($this->transfer(), ['refs' => [['module' => 'files', 'ids' => [$blob]]]]))
            ->assertUnprocessable();
        $this->assertDatabaseCount('module_stores', 0);
        $this->assertDatabaseCount('store_history', 0);
    }

    public function test_interrupted_staging_is_unowned_and_protected_until_reclaimed(): void
    {
        $disk = Storage::fake(config('files.disk'));
        $owner = $this->setUpVault();
        $run = $this->begin();
        $id = $this->post(route('account.transfer.stage', [$run, 'files']), [
            'file' => self::sealedUpload(1),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->assertIsString($id);
        $this->get(route('files.raw', $id))->assertNotFound();
        $this->get(route('account.transfer.staged', [$run, $id]))->assertOk();
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('account.transfer.staged', [$run, $id]))->assertNotFound();
        $this->actingAs($owner);
        $this->assertDatabaseCount('file_blobs', 0);

        config(['files.blob_orphan_grace_hours' => 0]);
        $this->travel(2)->minutes();
        $this->artisan('files:sweep-orphans')->assertSuccessful();
        $disk->assertExists('files/'.$id);

        $this->postJson(route('account.transfer.begin'), ['current_password' => 'password'])->assertConflict();
        $this->travel(61)->minutes();
        $this->getJson(route('account.transfer.status', $run))->assertJsonPath('state', 'expired');
        $this->artisan('account-transfer:expire')->assertSuccessful();
        $disk->assertMissing('files/'.$id);
        $newRun = $this->begin();
        $this->getJson(route('account.transfer.status', $run))->assertNotFound();
        $this->postJson(route('account.transfer.receive', $newRun), array_replace($this->transfer(), [
            'refs' => [['module' => 'files', 'ids' => [$id]]],
        ]))->assertUnprocessable();
        $this->assertDatabaseCount('module_stores', 0);
        $this->assertDatabaseCount('file_blobs', 0);
        $this->artisan('files:sweep-orphans')->assertSuccessful();
        $disk->assertMissing('files/'.$id);
    }

    public function test_reference_limit_applies_across_modules_before_publication(): void
    {
        $this->setUpVault();
        $run = $this->begin();
        $ids = array_fill(0, 12501, (string) Str::uuid());
        $this->postJson(route('account.transfer.receive', $run), array_replace($this->transfer(), [
            'refs' => [['module' => 'files', 'ids' => $ids], ['module' => 'gallery', 'ids' => $ids]],
        ]))->assertUnprocessable();
        $this->getJson(route('account.transfer.status', $run))->assertJsonPath('state', 'pending');
        $this->assertDatabaseCount('module_stores', 0);
    }

    public function test_staging_counts_previous_objects_against_the_current_quota(): void
    {
        Storage::fake(config('files.disk'));
        config(['files.quota_mb' => 1]);
        $this->setUpVault();
        $run = $this->begin();
        $first = $this->post(route('account.transfer.stage', [$run, 'files']), [
            'file' => self::sealedUpload(900),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->post(route('account.transfer.stage', [$run, 'files']), [
            'file' => self::sealedUpload(200),
        ], ['Accept' => 'application/json'])->assertStatus(413);
        $this->assertDatabaseCount('account_transfer_objects', 1);
        $this->assertDatabaseCount('file_blobs', 0);
        $this->assertDatabaseHas('account_transfer_runs', ['id' => $run, 'staged_objects' => 1]);
        config(['files.quota_mb' => 0]);

        $transfer = array_replace($this->transfer(), [
            'refs' => [['module' => 'files', 'ids' => [$first]]],
        ]);
        $transfer['roots'][0]['refs'] = $transfer['refs'];
        $this->postJson(route('account.transfer.receive', $run), $transfer)->assertOk();
        $this->assertDatabaseCount('file_blobs', 1);
    }

    public function test_a_large_compact_archive_publishes_all_retained_references_atomically(): void
    {
        $owner = $this->setUpVault();
        $run = $this->begin();
        $ids = [];
        $larger = getenv('LEDGERLINE_SCALE') === '1';
        $count = $larger ? 20000 : 6001;
        $versions = $larger ? 20 : 2;
        for ($i = 0; $i < $count; $i++) {
            $ids[] = (string) Str::uuid();
        }
        foreach (array_chunk($ids, 150) as $chunk) {
            $this->app['db']->table('account_transfer_objects')->insert(array_map(fn (string $blob): array => [
                'blob' => $blob, 'run_id' => $run, 'module' => 'files', 'ready' => true, 'size' => 45,
            ], $chunk));
        }
        $payload = $this->transfer();
        $payload['roots'][0]['store'] = 'files';
        $payload['roots'][0]['version'] = $versions;
        $payload['refs'] = [['module' => 'files', 'ids' => $ids]];
        $payload['roots'][0]['refs'] = range(0, count($ids));
        $this->postJson(route('account.transfer.receive', $run), $payload)->assertUnprocessable();
        $this->assertDatabaseCount('file_blobs', 0);
        $payload['roots'][0]['refs'] = range(0, count($ids) - 1);
        $past = $payload['roots'][0]['history'][0];
        $past['refs'] = array_reverse($payload['roots'][0]['refs']);
        foreach (range(1, $versions - 1) as $version) {
            $payload['roots'][0]['history'][$version - 1] = array_replace($past, ['version' => $version]);
        }
        $this->postJson(route('account.transfer.receive', $run), $payload)->assertOk()->assertJsonPath('state', 'completed');
        $this->assertDatabaseCount('file_blobs', count($ids));
        $this->assertDatabaseHas('file_blobs', ['blob' => end($ids), 'user_id' => $owner->id, 'size' => 45]);
        $this->assertDatabaseCount('transfer_history_blobs', count($ids) * $versions);
    }

    public function test_a_transferred_blob_is_kept_until_its_last_retained_root_expires(): void
    {
        $disk = Storage::fake(config('files.disk'));
        $owner = $this->setUpVault();
        $run = $this->begin();
        $blob = $this->post(route('account.transfer.stage', [$run, 'files']), [
            'file' => self::sealedUpload(1),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $transfer = $this->transfer();
        $transfer['roots'][0]['store'] = 'files';
        $transfer['refs'] = [['module' => 'files', 'ids' => [$blob]]];
        $transfer['roots'][0]['history'][0]['refs'] = [['module' => 'gallery', 'ids' => [$blob]]];
        $this->postJson(route('account.transfer.receive', $run), $transfer)->assertUnprocessable();
        $this->assertDatabaseCount('store_history', 0);
        $this->assertDatabaseCount('file_blobs', 0);
        $transfer['roots'][0]['history'][0]['refs'] = $transfer['refs'];
        $this->postJson(route('account.transfer.receive', $run), $transfer)->assertOk();
        $this->assertDatabaseCount('transfer_history_blobs', 1);

        config(['files.blob_orphan_grace_hours' => 0]);
        $this->travel(2)->minutes();
        $this->postJson(route('files.blobs.reconcile'), ['blobs' => [], 'allow_empty' => true])->assertOk();
        $this->deleteJson(route('files.blob.destroy', $blob))->assertOk()->assertJsonPath('deleted', false);
        $disk->assertExists('files/'.$blob);

        StoreHistory::query()->where('user_id', $owner->id)->where('version', 1)->delete();
        $this->assertDatabaseCount('transfer_history_blobs', 0);
        $this->postJson(route('files.blobs.reconcile'), ['blobs' => [], 'allow_empty' => true])->assertOk();
        $disk->assertMissing('files/'.$blob);
    }

    public function test_mail_and_its_ownership_publish_with_the_receipt(): void
    {
        Storage::fake(config('files.disk'));
        $owner = $this->setUpVault();
        $run = $this->begin();
        $id = $this->post(route('account.transfer.stage', [$run, 'mail']), [
            'file' => self::sealedUpload(1),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->assertIsString($id);
        $this->get(route('mail.raw', $id))->assertNotFound();
        $this->assertDatabaseCount('mail_messages', 0);

        $this->postJson(route('account.transfer.receive', $run), array_replace($this->transfer(), [
            'mail' => [[
                'id' => $id, 'folder' => 'Inbox', 'saved_at' => '2026-01-01T04:00:00Z', 'trashed' => true,
                'sealed_key' => self::memberKey('destination'), 'dedup' => str_repeat('a', 64),
                'envelope' => null, 'envelope_key' => null,
            ]],
        ]))->assertOk()->assertJson(['state' => 'completed', 'stores' => 1, 'mail' => 1]);
        $this->assertDatabaseHas('mail_messages', ['id' => $id, 'user_id' => $owner->id, 'folder' => 'Inbox']);
        $this->assertDatabaseHas('mail_blobs', ['blob' => $id, 'user_id' => $owner->id, 'size' => 1024]);
        $this->get(route('mail.raw', $id))->assertOk();
        $this->travel(2)->days();
        $this->artisan('account-transfer:expire')->assertSuccessful();
        $this->getJson(route('account.transfer.status', $run))->assertNotFound();
        $this->get(route('mail.raw', $id))->assertOk();
    }

    public function test_publish_refuses_a_destination_changed_after_start(): void
    {
        $owner = $this->setUpVault();
        $run = $this->begin();
        ModuleStore::create(['user_id' => $owner->id, 'module' => 'calendar', 'ciphertext' => self::sealed('existing'), 'version' => 1]);
        $this->postJson(route('account.transfer.receive', $run), $this->transfer())->assertConflict();
        $this->assertDatabaseCount('module_stores', 1);
        $this->assertDatabaseCount('store_history', 0);
        $this->getJson(route('account.transfer.status', $run))->assertJsonPath('state', 'pending');
    }

    public function test_erasure_blocks_new_transfer_bytes_and_publication(): void
    {
        Storage::fake(config('files.disk'));
        $owner = $this->setUpVault();
        $run = $this->begin();
        User::query()->whereKey($owner->id)->update(['purge_started_at' => now()]);

        $this->post(route('account.transfer.stage', [$run, 'files']), [
            'file' => self::sealedUpload(1),
        ], ['Accept' => 'application/json'])->assertConflict();
        $this->postJson(route('account.transfer.receive', $run), $this->transfer())->assertConflict();
        $this->postJson(route('account.transfer.begin'), ['current_password' => 'password'])->assertConflict();
        $this->assertDatabaseCount('account_transfer_objects', 0);
        $this->assertDatabaseCount('module_stores', 0);
    }

    private function begin(): string
    {
        $id = $this->postJson(route('account.transfer.begin'), ['current_password' => 'password'])
            ->assertCreated()->json('id');
        $this->assertIsString($id);

        return $id;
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
            'roots' => [[
                'store' => 'store:todos', 'version' => 2, 'ciphertext' => self::sealed('new root'),
                'refs' => [],
                'history' => [['version' => 1, 'ciphertext' => self::sealed('old root'), 'saved_at' => '2026-01-01T04:00:00Z', 'refs' => []]],
            ]],
            'refs' => [],
            'mail' => [],
        ];
    }
}
