<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_and_invoice_pages_never_render_old_settings(): void
    {
        $user = $this->signIn();
        UserSetting::for($user->id)->update(['company_name' => 'LegacyCompanyName', 'company_iban' => 'LegacyBankAccount']);

        foreach (['settings.company.edit', 'finance.index'] as $route) {
            $this->get(route($route))->assertOk()
                ->assertDontSee('LegacyCompanyName')
                ->assertDontSee('LegacyBankAccount')
                ->assertDontSee('/settings/company/logo')
                ->assertDontSee('/invoices/send');
        }

        $this->putJson(route('settings.company.update'), ['company_name' => 'Replacement'])->assertGone();
        $this->getJson(route('settings.company.logo'))->assertGone();
        $this->assertSame('LegacyCompanyName', UserSetting::for($user->id)->refresh()->company_name);
    }

    public function test_company_store_is_versioned_and_owner_scoped(): void
    {
        $this->signIn();
        $payload = ['ciphertext' => self::sealed('opaque-company-and-logo'), 'version' => 0];
        $this->putJson('/store/company', $payload)->assertOk()->assertJsonPath('version', 1);
        $this->putJson('/store/company', $payload)->assertConflict();
        $this->getJson('/store/company')->assertOk()->assertJsonPath('ciphertext', $payload['ciphertext']);

        $this->actingAs(User::factory()->create())->getJson('/store/company')
            ->assertOk()->assertJson(['ciphertext' => null, 'version' => 0]);
        $this->actingAs(User::factory()->create(['role' => 'user', 'modules' => ['notes']]))
            ->getJson('/store/company')->assertForbidden();
    }
}
