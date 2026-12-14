<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\GalleryBlob;
use App\Models\PublicShare;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * API: stateless public-share consumption  /api/v1/s/{token}/*
 *
 * These routes are PUBLIC (no auth:sanctum, no session) — the only credential
 * is the URL token. Clients decrypt using the fragment and optional password.
 */
class PublicShareApiTest extends TestCase
{
    use RefreshDatabase;

    // ─────────────────────────────────────────────────────── helpers ──────

    private function makeUser(): User
    {
        return User::factory()->create();
    }

    private function makeShare(User $owner, array $attrs = []): PublicShare
    {
        return PublicShare::create(array_merge([
            'token' => Str::random(22),
            'user_id' => $owner->id,
            'kind' => 'gallery_album',
            'sealed_manifest' => 'enc_manifest_placeholder',
            'blob_refs' => [],
            'allow_download' => true,
            'password_hash' => null,
            'expires_at' => null,
        ], $attrs));
    }

    /** Create a real gallery blob record + fake disk file, returns the blob UUID. */
    private function makeGalleryBlob(User $owner, PublicShare $share): string
    {
        Storage::fake(config('files.disk'));
        $ref = (string) Str::uuid();

        GalleryBlob::create([
            'blob' => $ref,
            'user_id' => $owner->id,
            'size' => 16,
        ]);

        Storage::disk(config('files.disk'))->put('gallery/'.$ref, 'ciphertext_bytes');

        $share->forceFill(['blob_refs' => [$ref]])->saveQuietly();

        return $ref;
    }

    // ─────────────────────────────────────────── meta ────────────────────

    public function test_meta_returns_share_info_for_public_share(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner);

        $resp = $this->getJson("/api/v1/s/{$share->token}/meta");

        $resp->assertOk()->assertJson([
            'found' => true,
            'expired' => false,
            'kind' => 'gallery_album',
            'needs_password' => false,
            'allow_download' => true,
        ]);
    }

    public function test_meta_returns_404_for_unknown_token(): void
    {
        $this->getJson('/api/v1/s/doesnotexist99/meta')->assertNotFound();
    }

    public function test_meta_returns_410_for_expired_share(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['expires_at' => now()->subDay()]);

        $this->getJson("/api/v1/s/{$share->token}/meta")
            ->assertStatus(410)
            ->assertJson(['found' => true, 'expired' => true]);
    }

    public function test_meta_indicates_password_required(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['password_hash' => Hash::make('s3cret')]);

        $this->getJson("/api/v1/s/{$share->token}/meta")
            ->assertOk()
            ->assertJson(['needs_password' => true]);
    }

    // ─────────────────────────────────────────── manifest (no password) ──

    public function test_manifest_streams_sealed_ciphertext_for_public_share(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['sealed_manifest' => 'my_sealed_blob']);

        $this->getJson("/api/v1/s/{$share->token}/manifest")
            ->assertOk()
            ->assertJson([
                'sealed' => 'my_sealed_blob',
                'allow_download' => true,
            ]);
    }

    public function test_manifest_increments_view_count(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner);

        $this->getJson("/api/v1/s/{$share->token}/manifest")->assertOk();

        $this->assertSame(1, $share->fresh()->views);
    }

    public function test_manifest_returns_404_for_expired_share(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['expires_at' => now()->subDay()]);

        $this->getJson("/api/v1/s/{$share->token}/manifest")->assertNotFound();
    }

    // ─────────────────────────────────────────── blob (no password) ──────

    public function test_blob_streams_bytes_for_valid_ref(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner);
        $ref = $this->makeGalleryBlob($owner, $share);

        $resp = $this->get("/api/v1/s/{$share->token}/blob/{$ref}");

        $resp->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        // Cache-Control directives are present; order varies by framework version.
        $this->assertStringContainsString('immutable', $resp->headers->get('Cache-Control', ''));
        $this->assertStringContainsString('max-age=31536000', $resp->headers->get('Cache-Control', ''));
    }

    public function test_blob_returns_404_for_ref_not_in_blob_refs(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner);
        $stray = (string) Str::uuid(); // valid UUID but not in blob_refs

        $this->get("/api/v1/s/{$share->token}/blob/{$stray}")->assertNotFound();
    }

    public function test_blob_returns_404_for_ref_owned_by_different_user(): void
    {
        Storage::fake(config('files.disk'));
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $share = $this->makeShare($owner);
        $ref = (string) Str::uuid();

        // Blob exists but belongs to $other, NOT $owner
        GalleryBlob::create(['blob' => $ref, 'user_id' => $other->id, 'size' => 8]);
        Storage::disk(config('files.disk'))->put('gallery/'.$ref, 'secret');
        $share->forceFill(['blob_refs' => [$ref]])->saveQuietly();

        $this->get("/api/v1/s/{$share->token}/blob/{$ref}")->assertNotFound();
    }

    public function test_preview_only_album_serves_only_its_listed_previews(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['allow_download' => false]);
        $preview = $this->makeGalleryBlob($owner, $share);
        $original = (string) Str::uuid();
        GalleryBlob::create(['blob' => $original, 'user_id' => $owner->id, 'size' => 6]);
        Storage::disk(config('files.disk'))->put('gallery/'.$original, 'sealed');

        $this->get("/api/v1/s/{$share->token}/blob/{$preview}")->assertOk();
        $this->get("/api/v1/s/{$share->token}/blob/{$original}")->assertNotFound();
    }

    public function test_file_share_download_flag_still_applies(): void
    {
        $share = $this->makeShare($this->makeUser(), ['kind' => 'file', 'allow_download' => false]);
        $ref = (string) Str::uuid();

        $this->get("/api/v1/s/{$share->token}/blob/{$ref}")->assertForbidden();
    }

    public function test_legacy_password_shares_stay_closed_even_with_a_grant(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['password_hash' => Hash::make('correct')]);
        $ref = $this->makeGalleryBlob($owner, $share);
        $url = "/api/v1/s/{$share->token}";

        $this->postJson("$url/unlock", ['password' => 'correct'])
            ->assertGone()->assertJsonMissingPath('grant')->assertHeader('X-RateLimit-Limit');
        $this->getJson("$url/manifest", ['X-Share-Grant' => 'legacy'])->assertForbidden();
        $this->get("$url/blob/$ref?grant=legacy")->assertForbidden();
    }
}
