<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SharedVault;
use App\Models\SharedVaultMember;
use App\Models\SharedVaultStore;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * HTTP-level tests for:
 *   GET    /vaults/{vault}/members           → list members with public key
 *   POST   /vaults/{vault}/rotate            → atomic key rotation + member removal
 *   DELETE /vaults/{vault}                   → vault deletion (cascades members + store)
 */
class VaultRotateTest extends TestCase
{
    use RefreshDatabase;

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeVault(User $owner): SharedVault
    {
        $vault = new SharedVault;
        $vault->owner_id = $owner->id;
        $vault->save();

        SharedVaultStore::create([
            'vault_id' => $vault->id,
            'sealed_manifest' => self::sealed('SEALED'),
            'version' => 1,
        ]);

        return $vault;
    }

    private function addMember(
        SharedVault $vault,
        User $user,
        string $role,
        string $status = 'active',
    ): SharedVaultMember {
        return SharedVaultMember::create([
            'vault_id' => $vault->id,
            'user_id' => $user->id,
            'role' => $role,
            'wrapped_vault_key' => self::memberKey('WRAPPED'),
            'recipient_fingerprint' => 'FP-'.$user->id,
            'status' => $status,
        ]);
    }

    private function rotatePayload(int $removeId, array $memberIds, int $version = 1): array
    {
        return [
            'sealed_manifest' => self::sealed('NEW-SEALED'),
            'expected_version' => $version,
            'members' => array_map(fn (int $id) => [
                'user_id' => $id,
                'wrapped_vault_key' => self::memberKey('REWRAPPED-'.$id),
            ], $memberIds),
            'remove_member_id' => $removeId,
        ];
    }

    // -------------------------------------------------------------------------
    // GET /vaults/{vault}/members
    // -------------------------------------------------------------------------

    public function test_members_index_requires_manager_role(): void
    {
        $owner = User::factory()->create();
        $vault = $this->makeVault($owner);

        // viewer
        $viewer = User::factory()->create();
        $this->addMember($vault, $viewer, 'viewer');
        $this->actingAs($viewer)
            ->getJson(route('vaults.members.index', $vault))
            ->assertNotFound();

        // editor
        $editor = User::factory()->create();
        $this->addMember($vault, $editor, 'editor');
        $this->actingAs($editor)
            ->getJson(route('vaults.members.index', $vault))
            ->assertNotFound();

        // non-member
        $outsider = User::factory()->create();
        $this->actingAs($outsider)
            ->getJson(route('vaults.members.index', $vault))
            ->assertNotFound();
    }

    public function test_members_index_returns_members_with_public_key(): void
    {
        $manager = User::factory()->create(['x25519_public_key' => 'MGR-PUB-KEY']);
        $member = User::factory()->create(['x25519_public_key' => 'MBR-PUB-KEY']);
        $vault = $this->makeVault($manager);
        $this->addMember($vault, $manager, 'manager');
        $memberRow = $this->addMember($vault, $member, 'viewer');

        $response = $this->actingAs($manager)
            ->getJson(route('vaults.members.index', $vault));

        $response->assertOk();
        $data = $response->json();
        $this->assertCount(2, $data);

        $mgrEntry = collect($data)->firstWhere('user_id', $manager->id);
        $this->assertNotNull($mgrEntry);
        $this->assertSame('MGR-PUB-KEY', $mgrEntry['public_key']);
        $this->assertArrayHasKey('role', $mgrEntry);
        $this->assertArrayHasKey('status', $mgrEntry);
        $this->assertArrayHasKey('recipient_fingerprint', $mgrEntry);
        // Must NOT expose wrapped vault key
        $this->assertArrayNotHasKey('wrapped_vault_key', $mgrEntry);
    }

    public function test_members_index_does_not_return_wrapped_vault_key(): void
    {
        $manager = User::factory()->create();
        $vault = $this->makeVault($manager);
        $this->addMember($vault, $manager, 'manager');

        $response = $this->actingAs($manager)
            ->getJson(route('vaults.members.index', $vault));

        $response->assertOk();
        foreach ($response->json() as $entry) {
            $this->assertArrayNotHasKey('wrapped_vault_key', $entry);
        }
    }

    // -------------------------------------------------------------------------
    // POST /vaults/{vault}/rotate — authorization
    // -------------------------------------------------------------------------

    public function test_rotate_requires_manager_role(): void
    {
        $owner = User::factory()->create();
        $vault = $this->makeVault($owner);
        $ownerM = $this->addMember($vault, $owner, 'manager');

        // viewer
        $viewer = User::factory()->create();
        $viewerM = $this->addMember($vault, $viewer, 'viewer');
        $this->actingAs($viewer)
            ->postJson(route('vaults.rotate', $vault), $this->rotatePayload($viewerM->id, [$owner->id]))
            ->assertNotFound();

        // editor
        $editor = User::factory()->create();
        $editorM = $this->addMember($vault, $editor, 'editor');
        $this->actingAs($editor)
            ->postJson(route('vaults.rotate', $vault), $this->rotatePayload($editorM->id, [$owner->id]))
            ->assertNotFound();

        // non-member
        $outsider = User::factory()->create();
        $this->actingAs($outsider)
            ->postJson(route('vaults.rotate', $vault), $this->rotatePayload($viewerM->id, [$owner->id]))
            ->assertNotFound();
    }

    // -------------------------------------------------------------------------
    // POST /vaults/{vault}/rotate — version conflict (409)
    // -------------------------------------------------------------------------

    public function test_rotate_returns_409_on_stale_expected_version(): void
    {
        $manager = User::factory()->create();
        $vault = $this->makeVault($manager);
        $mgr = $this->addMember($vault, $manager, 'manager');
        $other = User::factory()->create();
        $otherM = $this->addMember($vault, $other, 'viewer');

        $response = $this->actingAs($manager)
            ->postJson(route('vaults.rotate', $vault), $this->rotatePayload(
                $otherM->id,
                [$manager->id],
                version: 999, // wrong version
            ));

        $response->assertStatus(409);
        $response->assertJsonStructure(['version', 'sealed_manifest']);
        $this->assertSame(1, $response->json('version')); // current version
    }

    // -------------------------------------------------------------------------
    // POST /vaults/{vault}/rotate — happy path
    // -------------------------------------------------------------------------

    public function test_rotate_removes_member_updates_wrapped_keys_and_bumps_version(): void
    {
        $manager = User::factory()->create();
        $vault = $this->makeVault($manager);
        $mgr = $this->addMember($vault, $manager, 'manager');
        $memberA = User::factory()->create();
        $memberB = User::factory()->create();
        $mA = $this->addMember($vault, $memberA, 'viewer');
        $mB = $this->addMember($vault, $memberB, 'viewer');

        // Remove memberB, re-wrap for manager and memberA
        $response = $this->actingAs($manager)
            ->postJson(route('vaults.rotate', $vault), [
                'sealed_manifest' => self::sealed('NEW-SEALED-MANIFEST'),
                'expected_version' => 1,
                'members' => [
                    ['user_id' => $manager->id, 'wrapped_vault_key' => self::memberKey('NEW-MGR-WRAP')],
                    ['user_id' => $memberA->id, 'wrapped_vault_key' => self::memberKey('NEW-A-WRAP')],
                ],
                'remove_member_id' => $mB->id,
            ]);

        $response->assertOk();
        $response->assertJson(['version' => 2]);

        // memberB row deleted
        $this->assertNull(SharedVaultMember::find($mB->id));

        // Remaining members have updated wrapped keys
        $this->assertSame(self::memberKey('NEW-MGR-WRAP'), SharedVaultMember::find($mgr->id)?->wrapped_vault_key);
        $this->assertSame(self::memberKey('NEW-A-WRAP'), SharedVaultMember::find($mA->id)?->wrapped_vault_key);

        // Manifest and version updated
        $store = SharedVaultStore::where('vault_id', $vault->id)->first();
        $this->assertSame(self::sealed('NEW-SEALED-MANIFEST'), $store->sealed_manifest);
        $this->assertSame(2, (int) $store->version);
    }

    // -------------------------------------------------------------------------
    // POST /vaults/{vault}/rotate — validation: unknown/inactive member in list
    // -------------------------------------------------------------------------

    public function test_rotate_rejects_unknown_user_in_members_list(): void
    {
        $manager = User::factory()->create();
        $vault = $this->makeVault($manager);
        $mgr = $this->addMember($vault, $manager, 'manager');
        $victim = User::factory()->create();
        $victimM = $this->addMember($vault, $victim, 'viewer');

        $stranger = User::factory()->create(); // not a member

        $response = $this->actingAs($manager)
            ->postJson(route('vaults.rotate', $vault), [
                'sealed_manifest' => self::sealed('SEALED'),
                'expected_version' => 1,
                'members' => [
                    ['user_id' => $manager->id, 'wrapped_vault_key' => self::memberKey('WRAP')],
                    ['user_id' => $stranger->id, 'wrapped_vault_key' => self::memberKey('WRAP')], // not a member
                ],
                'remove_member_id' => $victimM->id,
            ]);

        $response->assertConflict();
    }

    public function test_pending_invite_gets_a_usable_wrap_after_rotation(): void
    {
        $manager = User::factory()->create();
        $vault = $this->makeVault($manager);
        $mgr = $this->addMember($vault, $manager, 'manager');
        $victim = User::factory()->create();
        $victimM = $this->addMember($vault, $victim, 'viewer');
        $pending = User::factory()->create();
        $invite = $this->addMember($vault, $pending, 'viewer', 'pending');

        $response = $this->actingAs($manager)
            ->postJson(route('vaults.rotate', $vault), [
                'sealed_manifest' => self::sealed('SEALED'),
                'expected_version' => 1,
                'members' => [
                    ['user_id' => $manager->id, 'wrapped_vault_key' => self::memberKey('WRAP')],
                    ['user_id' => $pending->id, 'wrapped_vault_key' => self::memberKey('WRAP')], // pending, preserve invitation
                ],
                'remove_member_id' => $victimM->id,
            ]);

        $response->assertOk()->assertJsonPath('version', 2);
        $this->assertSame(self::memberKey('WRAP'), $invite->refresh()->wrapped_vault_key);
        $this->actingAs($pending)->postJson(route('vaults.members.accept', [$vault, $invite]))->assertOk();
    }

    public function test_rotation_conflicts_when_an_invitation_has_been_accepted_since_the_member_list(): void
    {
        $manager = User::factory()->create();
        $vault = $this->makeVault($manager);
        $this->addMember($vault, $manager, 'manager');
        $leaving = $this->addMember($vault, User::factory()->create(), 'viewer');
        $newMember = User::factory()->create();
        $invite = $this->addMember($vault, $newMember, 'viewer', 'pending');

        $this->actingAs($newMember)->postJson(route('vaults.members.accept', [$vault, $invite]))->assertOk();

        $this->actingAs($manager)->postJson(route('vaults.rotate', $vault), $this->rotatePayload(
            $leaving->id,
            [$manager->id],
        ))->assertConflict()->assertJsonPath('version', 1);
        $this->assertNotNull($leaving->fresh());

        $this->postJson(route('vaults.rotate', $vault), $this->rotatePayload(
            $leaving->id,
            [$manager->id, $newMember->id],
        ))->assertOk()->assertJsonPath('version', 2);
    }

    // -------------------------------------------------------------------------
    // POST /vaults/{vault}/rotate — remove_member_id not belonging to vault
    // -------------------------------------------------------------------------

    public function test_rotate_rejects_remove_member_id_from_different_vault(): void
    {
        $manager = User::factory()->create();
        $vault = $this->makeVault($manager);
        $mgr = $this->addMember($vault, $manager, 'manager');

        // Create a member row on a completely different vault
        $otherOwner = User::factory()->create();
        $otherVault = $this->makeVault($otherOwner);
        $otherMember = User::factory()->create();
        $foreignRow = $this->addMember($otherVault, $otherMember, 'viewer');

        $response = $this->actingAs($manager)
            ->postJson(route('vaults.rotate', $vault), [
                'sealed_manifest' => self::sealed('SEALED'),
                'expected_version' => 1,
                'members' => [
                    ['user_id' => $manager->id, 'wrapped_vault_key' => self::memberKey('WRAP')],
                ],
                'remove_member_id' => $foreignRow->id, // belongs to another vault
            ]);

        $response->assertUnprocessable();
    }

    // -------------------------------------------------------------------------
    // DELETE /vaults/{vault}
    // -------------------------------------------------------------------------

    public function test_delete_vault_requires_manager_role(): void
    {
        $owner = User::factory()->create();
        $vault = $this->makeVault($owner);
        $this->addMember($vault, $owner, 'manager');

        $viewer = User::factory()->create();
        $this->addMember($vault, $viewer, 'viewer');
        $this->actingAs($viewer)
            ->deleteJson(route('vaults.destroy', $vault))
            ->assertNotFound();

        $editor = User::factory()->create();
        $this->addMember($vault, $editor, 'editor');
        $this->actingAs($editor)
            ->deleteJson(route('vaults.destroy', $vault))
            ->assertNotFound();

        $outsider = User::factory()->create();
        $this->actingAs($outsider)
            ->deleteJson(route('vaults.destroy', $vault))
            ->assertNotFound();
    }

    public function test_delete_vault_cascades_members_and_store(): void
    {
        $manager = User::factory()->create();
        $vault = $this->makeVault($manager);
        $mgr = $this->addMember($vault, $manager, 'manager');
        $other = User::factory()->create();
        $otherM = $this->addMember($vault, $other, 'viewer');

        $vaultId = $vault->id;

        $response = $this->actingAs($manager)
            ->deleteJson(route('vaults.destroy', $vault));

        $response->assertNoContent();

        $this->assertNull(SharedVault::find($vaultId));
        $this->assertNull(SharedVaultStore::find($vaultId));
        $this->assertNull(SharedVaultMember::find($mgr->id));
        $this->assertNull(SharedVaultMember::find($otherM->id));
    }
    // -------------------------------------------------------------------------
    // POST /vaults/{vault}/rotate — R4: manager cannot remove themselves
    // -------------------------------------------------------------------------

    public function test_rotate_rejects_manager_removing_themselves(): void
    {
        $manager = User::factory()->create();
        $vault = $this->makeVault($manager);
        $mgr = $this->addMember($vault, $manager, 'manager');
        $other = User::factory()->create();
        $otherM = $this->addMember($vault, $other, 'viewer');

        // Manager passes their own membership row as remove_member_id
        $response = $this->actingAs($manager)
            ->postJson(route('vaults.rotate', $vault), [
                'sealed_manifest' => self::sealed('SEALED'),
                'expected_version' => 1,
                'members' => [
                    ['user_id' => $other->id, 'wrapped_vault_key' => self::memberKey('WRAP')],
                ],
                'remove_member_id' => $mgr->id,
            ]);

        $response->assertUnprocessable();
        // Membership must NOT have been deleted
        $this->assertNotNull(SharedVaultMember::find($mgr->id));
    }
}
