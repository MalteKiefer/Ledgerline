<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\GalleryBlob;
use App\Models\PublicShare;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class GalleryShareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('files.disk'));
    }

    private function makeBlob(User $owner): string
    {
        $ref = (string) Str::uuid();
        Storage::disk(config('files.disk'))->put('gallery/'.$ref, 'ciphertext');
        GalleryBlob::create(['blob' => $ref, 'user_id' => $owner->id, 'size' => 10, 'created_at' => now()]);

        return $ref;
    }

    private function createShare(User $owner, array $refs, array $extra = []): string
    {
        return $this->actingAs($owner)->postJson(route('gallery.shares.store'), array_merge([
            'sealed_manifest' => self::sealed('SEALED', true),
            'blob_refs' => $refs,
            'allow_download' => false,
        ], $extra))->assertOk()->json('token');
    }

    public function test_a_stale_share_update_is_rejected_with_409(): void
    {
        $owner = User::factory()->create();
        $ref = (string) Str::uuid();
        Storage::disk(config('files.disk'))->put('gallery/'.$ref, 'ciphertext');
        GalleryBlob::create(['blob' => $ref, 'user_id' => $owner->id, 'size' => 10, 'created_at' => now()]);
        $token = $this->createShare($owner, [$ref]); // version 0

        // Update with the correct version → bumps to 1.
        $this->actingAs($owner)->putJson(route('gallery.shares.update', $token), [
            'sealed_manifest' => self::sealed('S2', true), 'blob_refs' => [$ref], 'allow_download' => false, 'expected_version' => 0,
        ])->assertOk()->assertJson(['version' => 1]);

        // A stale editor still on version 0 is refused — no clobber.
        $this->actingAs($owner)->putJson(route('gallery.shares.update', $token), [
            'sealed_manifest' => self::sealed('S3', true), 'blob_refs' => [$ref], 'allow_download' => false, 'expected_version' => 0,
        ])->assertStatus(409)->assertJson(['error' => 'version_conflict', 'version' => 1]);

        $this->assertSame(self::sealed('S2', true), PublicShare::where('token', $token)->first()->sealed_manifest);
    }

    public function test_owner_creates_a_share_and_public_can_read_it(): void
    {
        $owner = User::factory()->create();
        $ref = $this->makeBlob($owner);
        $token = $this->createShare($owner, [$ref]);

        $share = PublicShare::where('token', $token)->firstOrFail();
        $this->assertSame([$ref], $share->blob_refs);
        $this->assertNull($share->password_hash);

        // Public, unauthenticated access (a fresh session, not the owner's).
        $this->getJson(route('public.share.meta', $token))
            ->assertOk()->assertJson(['found' => true, 'needsPassword' => false, 'unlocked' => true]);
        $this->getJson(route('public.share.manifest', $token))
            ->assertOk()->assertJson(['sealed' => self::sealed('SEALED', true)]);
        $this->get(route('public.share.blob', ['token' => $token, 'ref' => $ref]))
            ->assertOk()
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertStreamedContent('ciphertext');

        $this->assertSame(1, (int) $share->fresh()->views);
    }

    public function test_blob_route_only_serves_allow_listed_owned_refs(): void
    {
        $owner = User::factory()->create();
        $listed = $this->makeBlob($owner);
        $unlisted = $this->makeBlob($owner);              // owned but not in the link
        $token = $this->createShare($owner, [$listed]);

        $this->get(route('public.share.blob', ['token' => $token, 'ref' => $listed]))->assertOk();
        $this->get(route('public.share.blob', ['token' => $token, 'ref' => $unlisted]))->assertNotFound();
        // A ref in the allow-list but owned by nobody in the ledger is refused too.
        $ghost = (string) Str::uuid();
        $token2 = $this->createShare($owner, [$ghost]);
        $this->get(route('public.share.blob', ['token' => $token2, 'ref' => $ghost]))->assertNotFound();
    }

    public function test_legacy_password_share_requires_owner_resealing(): void
    {
        $owner = User::factory()->create();
        $ref = $this->makeBlob($owner);
        $token = $this->createShare($owner, [$ref]);
        $share = PublicShare::where('token', $token)->firstOrFail();
        $share->forceFill(['password_hash' => Hash::make('hunter2secret')])->save();
        $this->withSession(['share_unlocked.'.$share->id => true]);
        $this->getJson(route('public.share.meta', $token))
            ->assertOk()->assertJson(['needsPassword' => true, 'unlocked' => false]);
        $this->postJson(route('public.share.unlock', $token), ['password' => 'hunter2secret'])->assertGone();
        $this->getJson(route('public.share.manifest', $token))->assertForbidden();
        $this->get(route('public.share.blob', ['token' => $token, 'ref' => $ref]))->assertForbidden();

        $this->actingAs($owner)->putJson(route('gallery.shares.update', $token), [
            'sealed_manifest' => 'argon2id-v1:'.self::sealed('SEALED', true), 'blob_refs' => [$ref], 'clear_password' => true, 'expected_version' => 0,
        ])->assertOk();
        $this->getJson(route('public.share.manifest', $token))->assertOk()->assertJson(['sealed' => 'argon2id-v1:'.self::sealed('SEALED', true)]);
        $this->get(route('public.share.blob', ['token' => $token, 'ref' => $ref]))->assertOk();
    }

    public function test_plaintext_password_is_rejected_on_creation_and_update(): void
    {
        $owner = User::factory()->create();
        $ref = $this->makeBlob($owner);
        $data = ['sealed_manifest' => self::sealed('SEALED', true), 'blob_refs' => [$ref], 'password' => 'secret'];
        $this->actingAs($owner)->postJson(route('gallery.shares.store'), $data)->assertGone();
        $this->assertDatabaseCount('public_shares', 0);
        $token = $this->createShare($owner, [$ref]);
        $this->putJson(route('gallery.shares.update', $token), $data)->assertGone();
        $this->assertNull(PublicShare::where('token', $token)->firstOrFail()->password_hash);
    }

    public function test_expired_share_is_not_served(): void
    {
        $owner = User::factory()->create();
        $ref = $this->makeBlob($owner);
        $token = $this->createShare($owner, [$ref]);
        PublicShare::where('token', $token)->update(['expires_at' => now()->subMinute()]);

        $this->getJson(route('public.share.meta', $token))->assertStatus(410);
        $this->getJson(route('public.share.manifest', $token))->assertNotFound();
        $this->get(route('public.share.blob', ['token' => $token, 'ref' => $ref]))->assertNotFound();
    }

    public function test_unknown_token_is_not_found(): void
    {
        $this->getJson(route('public.share.meta', 'doesnotexist'))->assertStatus(404);
    }

    public function test_share_owners_can_refresh_the_current_revision_without_blind_updates(): void
    {
        $owner = User::factory()->create();
        $ref = $this->makeBlob($owner);
        $token = $this->createShare($owner, [$ref]);
        $this->getJson(route('gallery.shares.version', $token))->assertExactJson(['version' => 0]);

        $payload = ['sealed_manifest' => self::sealed('UPDATE', true), 'blob_refs' => [$ref]];
        $this->putJson(route('gallery.shares.update', $token), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $this->putJson(route('gallery.shares.update', $token), $payload + ['expected_version' => 0])
            ->assertOk()->assertJsonPath('version', 1);
        $this->getJson(route('gallery.shares.version', $token))->assertExactJson(['version' => 1]);
    }

    public function test_share_management_is_owner_scoped(): void
    {
        $owner = User::factory()->create();
        $ref = $this->makeBlob($owner);
        $token = $this->createShare($owner, [$ref]);
        $other = User::factory()->create();

        $this->actingAs($other)->putJson(route('gallery.shares.update', $token), [
            'sealed_manifest' => self::sealed('X', true), 'blob_refs' => [$ref], 'allow_download' => false,
        ])->assertNotFound();
        $this->actingAs($other)->getJson(route('gallery.shares.version', $token))->assertNotFound();
        $this->deleteJson(route('gallery.shares.destroy', $token))->assertNotFound();
        $this->assertNotNull(PublicShare::where('token', $token)->first());

        $this->actingAs($owner)->deleteJson(route('gallery.shares.destroy', $token))->assertOk();
        $this->assertNull(PublicShare::where('token', $token)->first());
    }
}
