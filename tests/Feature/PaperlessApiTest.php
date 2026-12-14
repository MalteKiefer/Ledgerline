<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaperlessApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_clients_cannot_transfer_documents_or_metadata(): void
    {
        Http::fake();
        $token = User::factory()->create()->createToken('phone', ['device'])->plainTextToken;
        $this->getJson('/api/v1/paperless/terms')->assertUnauthorized();
        foreach (['terms', 'documents', 'sync'] as $path) {
            $this->postJson('/api/v1/paperless/'.$path)->assertUnauthorized();
        }

        $this->withToken($token)->getJson('/api/v1/paperless/terms')->assertGone();
        foreach (['terms', 'documents', 'sync'] as $path) {
            $this->postJson('/api/v1/paperless/'.$path)->assertGone();
        }
        Http::assertNothingSent();
    }
}
