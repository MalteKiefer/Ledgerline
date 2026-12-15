<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\PurgeUserAccount;
use App\Enums\VaultRole;
use App\Models\SharedFolderBlob;
use App\Models\SharedVault;
use App\Models\SharedVaultMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SharedVaultOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_accounts_authorize_the_same_vault_and_its_existing_grants_move_intact(): void
    {
        [$source, $target, $vault, $member, $blob] = $this->fixture();
        $guest = User::factory()->create();
        $invitation = $vault->members()->create([
            'user_id' => $guest->id, 'status' => 'pending', 'role' => VaultRole::Viewer,
            'wrapped_vault_key' => 'guest-wrap',
        ]);

        $offer = $this->offer($source, $vault, $member);
        $this->actingAs($guest)->postJson(route('account.shared-ownership.accept', $offer), ['current_password' => 'password'])
            ->assertNotFound();
        $this->actingAs($target)->getJson(route('account.shared-ownership.index'))
            ->assertOk()->assertJsonPath('offers.0.id', $offer)->assertJsonPath('offers.0.vault_id', $vault->id);
        $this->postJson(route('account.shared-ownership.accept', $offer), ['current_password' => 'incorrect'])
            ->assertUnprocessable();
        $this->assertSame($source->id, $vault->refresh()->owner_id);
        $this->postJson(route('account.shared-ownership.accept', $offer), ['current_password' => 'password'])
            ->assertOk()->assertJsonPath('ok', true);
        $this->postJson(route('account.shared-ownership.accept', $offer), ['current_password' => 'password'])
            ->assertOk();
        $this->assertSame($target->id, $vault->refresh()->owner_id);
        $this->assertSame('target-wrap', $member->refresh()->wrapped_vault_key);
        $this->assertSame('pending', $invitation->refresh()->status);
        $this->assertSame('guest-wrap', $invitation->wrapped_vault_key);
        $this->assertSame('opaque-root', $vault->store()->firstOrFail()->sealed_manifest);
        $this->assertSame($target->id, $blob->refresh()->owner_id);
        $this->assertFalse($vault->members()->where('user_id', $source->id)->exists());

        app(PurgeUserAccount::class)->handle($source);
        $this->assertSame($target->id, $vault->refresh()->owner_id);
        Storage::disk('local')->assertExists('shared-folders/'.$blob->blob);
    }

    public function test_changed_root_or_erasure_leaves_the_source_as_owner(): void
    {
        [$source, $target, $vault, $member] = $this->fixture();
        $offer = $this->offer($source, $vault, $member);
        $vault->store()->update(['version' => 2]);
        $this->actingAs($target)->postJson(route('account.shared-ownership.accept', $offer), ['current_password' => 'password'])
            ->assertConflict();
        $offer = $this->offer($source, $vault, $member);
        $source->forceFill(['purge_started_at' => now()])->save();
        $this->actingAs($target)->postJson(route('account.shared-ownership.accept', $offer), ['current_password' => 'password'])
            ->assertConflict();
        $this->assertSame($source->id, $vault->refresh()->owner_id);
    }

    public function test_the_source_can_withdraw_an_offer_before_acceptance(): void
    {
        [$source, $target, $vault, $member] = $this->fixture();
        $offer = $this->offer($source, $vault, $member);
        $this->actingAs($target)->deleteJson(route('account.shared-ownership.cancel', $offer), ['current_password' => 'password'])
            ->assertNotFound();
        $this->actingAs($source)->deleteJson(route('account.shared-ownership.cancel', $offer), ['current_password' => 'password'])
            ->assertOk();
        $this->actingAs($target)->postJson(route('account.shared-ownership.accept', $offer), ['current_password' => 'password'])
            ->assertNotFound();
        $this->assertSame($source->id, $vault->refresh()->owner_id);
    }

    public function test_unverified_managers_and_insufficient_target_quota_fail_closed(): void
    {
        [$source, $target, $vault, $member, $blob] = $this->fixture();
        $member->update(['status' => 'pending']);
        $this->actingAs($source)->postJson(route('account.shared-ownership.offer', $vault), [
            'member' => $member->id, 'current_password' => 'password',
        ])->assertUnprocessable();
        $member->update(['status' => 'active']);
        $this->actingAs($target)->postJson(route('account.shared-ownership.offer', $vault), [
            'member' => $member->id, 'current_password' => 'password',
        ])->assertNotFound();
        $offer = $this->offer($source, $vault, $member);
        $target->forceFill(['files_quota_mb' => 1])->save();
        $blob->update(['size' => 2 * 1024 * 1024]);
        $this->actingAs($target)->postJson(route('account.shared-ownership.accept', $offer), ['current_password' => 'password'])
            ->assertStatus(413);
        $this->assertSame($source->id, $vault->refresh()->owner_id);
        $this->assertSame($source->id, $blob->refresh()->owner_id);
    }

    /** @return array{User, User, SharedVault, SharedVaultMember, SharedFolderBlob} */
    private function fixture(): array
    {
        config(['files.disk' => 'local']);
        Storage::fake('local');
        $source = User::factory()->admin()->create();
        $target = User::factory()->admin()->create();
        $target->forceFill(['public_key_fingerprint' => 'fingerprint', 'x25519_public_key' => 'ec-key', 'mlkem_public_key' => 'hybrid-key'])->save();
        $vault = SharedVault::forceCreate(['owner_id' => $source->id, 'kind' => 'folder']);
        $vault->store()->create(['version' => 1, 'sealed_manifest' => 'opaque-root']);
        $vault->members()->create([
            'user_id' => $source->id, 'status' => 'active', 'role' => VaultRole::Manager,
            'wrapped_vault_key' => 'source-wrap',
        ]);
        $member = $vault->members()->create([
            'user_id' => $target->id, 'status' => 'active', 'role' => VaultRole::Manager,
            'wrapped_vault_key' => 'target-wrap', 'recipient_fingerprint' => 'fingerprint',
        ]);
        $blob = SharedFolderBlob::create([
            'vault_id' => $vault->id, 'owner_id' => $source->id, 'blob' => (string) Str::uuid(),
            'size' => 10, 'created_at' => now(),
        ]);
        Storage::disk('local')->put('shared-folders/'.$blob->blob, 'ciphertext');

        return [$source, $target, $vault, $member, $blob];
    }

    private function offer(User $source, SharedVault $vault, SharedVaultMember $member): string
    {
        $id = $this->actingAs($source)->postJson(route('account.shared-ownership.offer', $vault), [
            'member' => $member->id, 'current_password' => 'password',
        ])->assertCreated()->json('id');
        $this->assertIsString($id);

        return $id;
    }
}
