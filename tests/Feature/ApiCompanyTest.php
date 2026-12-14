<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiCompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_plaintext_api_is_retired_behind_authentication(): void
    {
        $this->getJson('/api/v1/company')->assertUnauthorized();
        $token = User::factory()->create()->createToken('phone', ['device'])->plainTextToken;
        $this->withToken($token);
        $this->getJson('/api/v1/company')->assertGone();
        $this->putJson('/api/v1/company', ['company_name' => 'Legacy'])->assertGone();
        $this->getJson('/api/v1/company/logo')->assertGone();
    }
}
