<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AvatarApiTest extends TestCase
{
    use RefreshDatabase;

    private function bearer(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('device')->plainTextToken];
    }

    public function test_avatar_requires_a_bearer(): void
    {
        $this->get('/api/v1/avatar')->assertStatus(401);
    }

    public function test_devices_cannot_discover_or_replace_legacy_avatar_bytes(): void
    {
        $disk = Storage::fake(config('files.disk'));
        $disk->put('avatars/u1.png', 'PNGDATA');
        $user = User::factory()->create(['avatar' => 'avatars/u1.png']);
        $h = $this->bearer($user);
        $this->getJson('/api/v1/me', $h)->assertOk()
            ->assertJsonMissingPath('user.has_avatar')->assertJsonMissingPath('user.avatar');
        $this->getJson('/api/v1/avatar', $h)->assertGone()->assertDontSee('PNGDATA');
        $this->postJson('/api/v1/avatar', ['avatar' => 'private'], $h)->assertGone();
        $this->deleteJson('/api/v1/avatar', [], $h)->assertGone();
        $this->assertSame('PNGDATA', $disk->get('avatars/u1.png'));
    }
}
