<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FileBlob;
use App\Models\SharedFolderBlob;
use App\Models\SharedVault;
use App\Models\SharedVaultMember;
use App\Models\SharedVaultStore;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SharedFolderBlobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('files.disk'));
    }

    public function test_ledger_row_persists_and_cascades_on_vault_delete(): void
    {
        $owner = User::factory()->create();
        $vault = new SharedVault;
        $vault->owner_id = $owner->id;
        $vault->kind = 'folder';
        $vault->save();

        $blob = (string) Str::uuid();
        SharedFolderBlob::create(['blob' => $blob, 'vault_id' => $vault->id, 'owner_id' => $owner->id, 'size' => 42, 'created_at' => now()]);
        $this->assertNotNull(SharedFolderBlob::find($blob));

        $vault->delete();
        $this->assertNull(SharedFolderBlob::find($blob));
    }

    private function folderVaultWith(User $owner, ?User $member = null, string $role = 'editor'): SharedVault
    {
        $vault = new SharedVault;
        $vault->owner_id = $owner->id;
        $vault->kind = 'folder';
        $vault->save();
        SharedVaultStore::create(['vault_id' => $vault->id, 'version' => 0]);
        SharedVaultMember::create(['vault_id' => $vault->id, 'user_id' => $owner->id, 'role' => 'manager', 'status' => 'active', 'wrapped_vault_key' => self::memberKey('wk')]);
        if ($member) {
            SharedVaultMember::create(['vault_id' => $vault->id, 'user_id' => $member->id, 'role' => $role, 'status' => 'active', 'wrapped_vault_key' => self::memberKey('wk')]);
        }

        return $vault;
    }

    public function test_editor_can_upload_and_member_can_read(): void
    {
        $owner = User::factory()->create();
        $editor = User::factory()->create();
        $vault = $this->folderVaultWith($owner, $editor, 'editor');

        $blob = $this->actingAs($editor)->post(route('vaults.blobs.upload', $vault), [
            'file' => self::sealedUpload(8),
        ])->assertCreated()->json('id');

        // Owner is the quota owner regardless of who uploaded.
        $row = SharedFolderBlob::find($blob);
        $this->assertSame($owner->id, (int) $row->owner_id);
        $this->assertSame($vault->id, $row->vault_id);

        Storage::disk(config('files.disk'))->assertExists('shared-folders/'.$blob);
        $this->actingAs($editor)->get(route('vaults.blobs.raw', ['vault' => $vault->id, 'blob' => $blob]))->assertOk();
    }

    public function test_chunk_session_cannot_be_replayed_in_another_folder_or_after_revocation(): void
    {
        $owner = User::factory()->create();
        $editor = User::factory()->create();
        $folder = $this->folderVaultWith($owner, $editor);
        $other = $this->folderVaultWith($owner, $editor);
        $token = (string) Str::uuid();
        $id = (string) Str::uuid();
        Cache::put('chunk-upload:shared-folders:'.$token, [
            'actor' => $editor->id, 'owner' => $owner->id, 'vault_id' => $folder->id,
            'key' => 'shared-folders/'.$id, 'id' => $id, 'uploadId' => 'session', 'size' => 1024,
        ]);
        $this->actingAs($editor);
        $this->postJson(route('vaults.blobs.upload.abort', $other), compact('token'))->assertNotFound();
        SharedVaultMember::where('vault_id', $folder->id)->where('user_id', $editor->id)->delete();
        $this->postJson(route('vaults.blobs.upload.abort', $folder), compact('token'))->assertNotFound();
        $this->assertTrue(Cache::has('chunk-upload:shared-folders:'.$token));
    }

    public function test_viewer_cannot_upload(): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $vault = $this->folderVaultWith($owner, $viewer, 'viewer');

        $this->actingAs($viewer)->post(route('vaults.blobs.upload', $vault), [
            'file' => self::sealedUpload(8),
        ])->assertNotFound(); // policy denyAsNotFound
    }

    public function test_non_member_cannot_read_or_upload(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $vault = $this->folderVaultWith($owner);
        $blob = (string) Str::uuid();
        Storage::disk(config('files.disk'))->put('shared-folders/'.$blob, 'x');
        SharedFolderBlob::create(['blob' => $blob, 'vault_id' => $vault->id, 'owner_id' => $owner->id, 'size' => 1, 'created_at' => now()]);

        $this->actingAs($stranger)->get(route('vaults.blobs.raw', ['vault' => $vault->id, 'blob' => $blob]))->assertNotFound();
        $this->actingAs($stranger)->post(route('vaults.blobs.upload', $vault), ['file' => self::sealedUpload(1)])->assertNotFound();
    }

    public function test_upload_is_rejected_over_owner_quota(): void
    {
        config(['files.quota_mb' => 1]);
        $owner = User::factory()->create();
        $editor = User::factory()->create();
        $vault = $this->folderVaultWith($owner, $editor, 'editor');
        // Owner already fills their 1 MiB quota with personal files.
        FileBlob::create(['blob' => (string) Str::uuid(), 'user_id' => $owner->id, 'size' => 1024 * 1024, 'created_at' => now()]);

        $this->actingAs($editor)->post(route('vaults.blobs.upload', $vault), [
            'file' => self::sealedUpload(4),
        ])->assertStatus(413);
    }

    public function test_reconcile_is_vault_scoped(): void
    {
        $owner = User::factory()->create();
        $vault = $this->folderVaultWith($owner);
        $disk = Storage::disk(config('files.disk'));
        $live = (string) Str::uuid();
        $orphan = (string) Str::uuid();
        foreach ([$live, $orphan] as $b) {
            $disk->put('shared-folders/'.$b, 'x');
        }
        SharedFolderBlob::create(['blob' => $live, 'vault_id' => $vault->id, 'owner_id' => $owner->id, 'size' => 5, 'created_at' => now()->subDays(3)]);
        SharedFolderBlob::create(['blob' => $orphan, 'vault_id' => $vault->id, 'owner_id' => $owner->id, 'size' => 5, 'created_at' => now()->subDays(3)]);

        $this->actingAs($owner)->postJson(route('vaults.blobs.reconcile', $vault), ['blobs' => [$live]])->assertOk();
        $this->assertNotNull(SharedFolderBlob::find($live));
        $this->assertNull(SharedFolderBlob::find($orphan));
    }

    public function test_viewer_cannot_reconcile(): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $vault = $this->folderVaultWith($owner, $viewer, 'viewer');

        // Reconcile is destructive (editor+); viewer gets 404 (denyAsNotFound).
        $this->actingAs($viewer)
            ->postJson(route('vaults.blobs.reconcile', $vault), ['blobs' => []])
            ->assertNotFound();
    }

    public function test_viewer_can_read_usage(): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $vault = $this->folderVaultWith($owner, $viewer, 'viewer');

        // Usage is a read-only quota view; viewer must be allowed.
        $response = $this->actingAs($viewer)
            ->getJson(route('vaults.blobs.usage', $vault))
            ->assertOk();

        $this->assertArrayHasKey('used', $response->json());
        $this->assertArrayHasKey('quota', $response->json());
    }

    public function test_editor_cannot_reconcile_but_manager_can(): void
    {
        $owner = User::factory()->create();
        $editor = User::factory()->create();
        $vault = $this->folderVaultWith($owner, $editor, 'editor');
        $disk = Storage::disk(config('files.disk'));

        // One aged orphan blob (not referenced by any live set).
        $orphan = (string) Str::uuid();
        $disk->put('shared-folders/'.$orphan, 'x');
        SharedFolderBlob::create([
            'blob' => $orphan,
            'vault_id' => $vault->id,
            'owner_id' => $owner->id,
            'size' => 10,
            'created_at' => now()->subDays(3),
        ]);

        // Reconcile is DESTRUCTIVE (prunes the whole vault ledger), so it is
        // MANAGE-only — an editor must not be able to wipe the owner's + other
        // members' blobs from a stale live-set. Denied as 404 (existence hidden).
        $this->actingAs($editor)
            ->postJson(route('vaults.blobs.reconcile', $vault), ['blobs' => [], 'allow_empty' => 1])
            ->assertStatus(404);
        $this->assertNotNull(SharedFolderBlob::find($orphan)); // untouched

        // An empty live-set on a non-empty ledger needs the explicit allow_empty
        // acknowledgement (floor guard against a degraded-index wipe).
        $this->actingAs($owner)
            ->postJson(route('vaults.blobs.reconcile', $vault), ['blobs' => []])
            ->assertStatus(422);
        $this->assertNotNull(SharedFolderBlob::find($orphan));

        // The manager (owner) with allow_empty reaps the orphan.
        $this->actingAs($owner)
            ->postJson(route('vaults.blobs.reconcile', $vault), ['blobs' => [], 'allow_empty' => 1])
            ->assertOk()
            ->assertJsonStructure(['used', 'quota']);

        $this->assertNull(SharedFolderBlob::find($orphan));
        $disk->assertMissing('shared-folders/'.$orphan);
    }
}
