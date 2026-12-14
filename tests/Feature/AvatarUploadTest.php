<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AvatarUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('files.disk'));
    }

    public function test_profile_rejects_plain_avatar_upload_read_and_delete(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->post('/profile/avatar', ['avatar' => UploadedFile::fake()->createWithContent('me.png', 'private')])->assertGone();
        $this->get('/profile/avatar')->assertGone();
        $this->delete('/profile/avatar')->assertGone();
        $this->assertNull($user->fresh()->avatar);
        $this->assertSame([], Storage::disk(config('files.disk'))->allFiles('avatars'));
    }

    public function test_profile_ciphertext_is_visible_only_to_its_owner(): void
    {
        $owner = User::factory()->create();
        $sealed = base64_encode(random_bytes(96));
        $this->actingAs($owner)->putJson('/store/profile', ['version' => 0, 'ciphertext' => $sealed])->assertSuccessful();
        $this->getJson('/store/profile')->assertOk()->assertJsonPath('ciphertext', $sealed);
        $this->actingAs(User::factory()->admin()->create())->getJson('/store/profile')
            ->assertOk()->assertJsonPath('ciphertext', null);
    }
}
