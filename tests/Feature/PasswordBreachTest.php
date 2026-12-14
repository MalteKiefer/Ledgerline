<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PasswordBreachTest extends TestCase
{
    use RefreshDatabase;

    public function test_requires_authentication(): void
    {
        $this->get(route('passwords.breach', ['prefix' => 'ABCDE']))->assertRedirect(route('login'));
    }

    public function test_never_forwards_or_echoes_a_private_prefix(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create())
            ->getJson(route('passwords.breach', ['prefix' => 'ABCDE']))
            ->assertGone()->assertDontSee('ABCDE');
        Http::assertNothingSent();
    }
}
