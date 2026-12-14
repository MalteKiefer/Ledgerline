<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_view_the_profile(): void
    {
        $this->get(route('profile'))->assertRedirect(route('login'));
    }

    public function test_profile_shows_the_account_details(): void
    {
        $user = User::factory()->create([
            'name' => 'Grace Hopper',
            'email' => 'grace@example.com',
        ]);

        // Name + email head the hub and are detailed on the account sub-page.
        $this->actingAs($user)
            ->get(route('profile'))
            ->assertOk()
            ->assertSee('Grace Hopper')
            ->assertSee('grace@example.com');
        $this->actingAs($user)
            ->get(route('profile.account'))
            ->assertOk()
            ->assertSee('grace@example.com');
    }

    public function test_profile_uses_the_private_avatar_store_and_never_renders_the_legacy_path(): void
    {
        $user = User::factory()->create(['avatar' => 'avatars/1.png']);
        foreach (['profile', 'profile.account'] as $name) {
            $this->actingAs($user)->get(route($name))->assertOk()
                ->assertSee('$store.privateAvatar', false)
                ->assertDontSee('avatars/1.png')
                ->assertDontSee(route('profile.avatar'));
        }
    }
}
