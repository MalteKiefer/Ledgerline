<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PasswordIconTest extends TestCase
{
    use RefreshDatabase;

    public function test_icon_endpoint_requires_authentication(): void
    {
        $this->get(route('passwords.icon', ['domain' => 'example.com']))->assertRedirect(route('login'));
    }

    public function test_never_forwards_or_echoes_a_private_domain(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create())
            ->getJson(route('passwords.icon', ['domain' => 'private.example.com']))
            ->assertGone()->assertDontSee('private.example.com');
        Http::assertNothingSent();
    }
}
