<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\ModuleStoreController;
use App\Models\BlobAuditLog;
use App\Models\ModuleStore;
use App\Models\StoreHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_modules_reject_clear_metadata_without_echoing_or_recording_it(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $marker = bin2hex(random_bytes(16));
        $valid = ['ciphertext' => self::sealed('example'), 'version' => 0];
        foreach (ModuleStoreController::MODULES as $module) {
            $url = route('module-store.save', $module);
            foreach ([['title' => $marker], ['shards' => [$marker => fake()->uuid()]], ['ciphertext' => $marker]] as $extra) {
                $this->putJson($url, $extra + $valid)->assertUnprocessable()->assertDontSee($marker);
            }
        }
        $this->assertDatabaseCount('module_stores', 0);
        $this->assertSame(0, StoreHistory::query()->count());
        $this->assertDatabaseCount('blob_audit_log', 0);
    }

    public function test_invalid_envelopes_never_reach_live_or_history_storage(): void
    {
        $this->actingAs(User::factory()->create());
        $valid = self::sealed('private note');
        foreach (['private note', self::sealed('short', true), str_replace('"suite":1', '"suite":2', $valid), '{"title":"private note",'.substr($valid, 1), '{"suite":1,'.substr($valid, 1)] as $invalid) {
            $this->putJson(route('module-store.save', 'notes'), ['ciphertext' => $invalid, 'version' => 0])->assertUnprocessable();
        }
        $this->assertSame(0, ModuleStore::query()->count());
        $this->assertSame(0, StoreHistory::query()->count());
    }

    public function test_a_fresh_user_gets_an_empty_module_store(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson(route('module-store.show', 'notes'))
            ->assertOk()
            ->assertExactJson(['ciphertext' => null, 'version' => 0]);
    }

    public function test_an_unknown_module_is_a_404(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson(route('module-store.show', 'bogus'))
            ->assertNotFound();
    }

    public function test_calendar_is_an_allowed_module(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->putJson(route('module-store.save', 'calendar'), ['ciphertext' => self::sealed('cal'), 'version' => 0])
            ->assertOk()
            ->assertJson(['version' => 1]);

        $this->actingAs($user)->getJson(route('module-store.show', 'calendar'))
            ->assertOk()
            ->assertJson(['ciphertext' => self::sealed('cal'), 'version' => 1]);
    }

    public function test_saving_advances_the_version_and_persists(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->putJson(route('module-store.save', 'notes'), ['ciphertext' => self::sealed('x'), 'version' => 0])
            ->assertOk()
            ->assertJson(['version' => 1]);

        $this->assertSame(self::sealed('x'), ModuleStore::query()->where('user_id', $user->id)->where('module', 'notes')->value('ciphertext'));
        $this->assertSame(1, (int) ModuleStore::query()->where('user_id', $user->id)->where('module', 'notes')->value('version'));
    }

    public function test_a_version_conflict_leaves_a_store_conflict_trail(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->putJson(route('module-store.save', 'notes'), ['ciphertext' => self::sealed('a'), 'version' => 0])->assertOk();
        // Stale write at version 0 (server is at 1) → 409.
        $this->actingAs($user)->putJson(route('module-store.save', 'notes'), ['ciphertext' => self::sealed('b'), 'version' => 0])->assertStatus(409);

        $this->assertDatabaseHas('blob_audit_log', [
            'module' => 'store:notes',
            'action' => 'store_conflict',
            'result' => 'conflict',
        ]);
    }

    public function test_each_write_leaves_a_forensic_root_write_trail(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->putJson(route('module-store.save', 'explore'), ['ciphertext' => self::sealed('aaaaaa'), 'version' => 0])->assertOk();
        $this->actingAs($user)->putJson(route('module-store.save', 'explore'), ['ciphertext' => self::sealed('bb'), 'version' => 1])->assertOk();

        $rows = BlobAuditLog::query()->where('module', 'store:explore')->where('action', 'root_write')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        // The trail records version + ciphertext hash + byte length (a shrink between
        // versions is the smoking gun for a dropped-records overwrite). Never plaintext.
        $this->assertSame(1, $rows[0]->meta['version']);
        $this->assertSame(strlen(self::sealed('aaaaaa')), $rows[0]->meta['bytes']);
        $this->assertSame(strlen(self::sealed('bb')), $rows[1]->meta['bytes']);
        $this->assertSame(hash('sha256', self::sealed('aaaaaa')), $rows[0]->sha256);
    }

    public function test_root_write_rejects_client_sent_record_counts(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->putJson(route('module-store.save', 'notes'), [
            'ciphertext' => self::sealed('aaaa'), 'version' => 0, 'counts' => ['notes' => 5, 'tags' => 2],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('blob_audit_log', 0);
    }

    public function test_audit_omits_record_counts(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->putJson(route('module-store.save', 'notes'), ['ciphertext' => self::sealed('aaaa'), 'version' => 0])->assertOk();

        $row = BlobAuditLog::query()->where('module', 'store:notes')->where('action', 'root_write')->firstOrFail();
        $this->assertArrayNotHasKey('counts', $row->meta);
        $this->assertArrayNotHasKey('count_total', $row->meta);
    }

    public function test_modules_are_isolated_from_each_other(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->putJson(route('module-store.save', 'notes'), ['ciphertext' => self::sealed('n'), 'version' => 0])
            ->assertOk();

        // A different module is still empty — the notes write did not touch it.
        $this->actingAs($user)->getJson(route('module-store.show', 'todos'))
            ->assertOk()
            ->assertExactJson(['ciphertext' => null, 'version' => 0]);
    }

    public function test_a_stale_version_is_rejected_with_conflict(): void
    {
        $user = User::factory()->create();

        // First write moves the server to version 1.
        $this->actingAs($user)->putJson(route('module-store.save', 'notes'), ['ciphertext' => self::sealed('x'), 'version' => 0])
            ->assertOk();

        // A second write still based on version 0 is a lost-update conflict.
        $this->actingAs($user)->putJson(route('module-store.save', 'notes'), ['ciphertext' => self::sealed('y'), 'version' => 0])
            ->assertStatus(409)
            ->assertJson(['error' => 'version_conflict']);

        // The stale write did not overwrite the stored manifest.
        $this->assertSame(self::sealed('x'), ModuleStore::query()->where('user_id', $user->id)->where('module', 'notes')->value('ciphertext'));
    }

    public function test_a_matching_etag_returns_304_and_a_write_invalidates_it(): void
    {
        $user = User::factory()->create();

        // Even an empty module store emits a version-derived ETag.
        $first = $this->actingAs($user)->getJson(route('module-store.show', 'notes'))->assertOk();
        $etag = $first->headers->get('ETag');
        $this->assertNotNull($etag);

        // Re-GET with the matching If-None-Match → bodyless 304.
        $revalidated = $this->actingAs($user)->getJson(route('module-store.show', 'notes'), ['If-None-Match' => $etag]);
        $revalidated->assertStatus(304);
        $this->assertSame('', $revalidated->getContent());

        // A write bumps the version, so the ETag must change.
        $this->actingAs($user)->putJson(route('module-store.save', 'notes'), ['ciphertext' => self::sealed('x'), 'version' => 0])
            ->assertOk();

        $afterWrite = $this->actingAs($user)->getJson(route('module-store.show', 'notes'))->assertOk();
        $newEtag = $afterWrite->headers->get('ETag');
        $this->assertNotSame($etag, $newEtag);

        // The stale ETag no longer matches → fresh 200 with the current ciphertext.
        $this->actingAs($user)->getJson(route('module-store.show', 'notes'), ['If-None-Match' => $etag])
            ->assertOk()
            ->assertJson(['ciphertext' => self::sealed('x'), 'version' => 1]);
    }
}
