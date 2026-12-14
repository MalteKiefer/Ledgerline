<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MailAccountWebTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_mail_page_renders(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/mail')->assertOk();
    }

    public function test_no_web_or_device_route_accepts_imap_credentials_or_plaintext(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        foreach (['/mail', '/api/v1/mail'] as $prefix) {
            $this->postJson($prefix.'/accounts', ['password' => 'local-only'])->assertNotFound();
            $this->postJson($prefix.'/accounts/1/sync')->assertNotFound();
            $this->postJson($prefix.'/messages/1/pushback', ['raw_b64' => 'raw'])->assertNotFound();
            $this->postJson($prefix.'/messages/1/delete-origin')->assertNotFound();
        }
        $this->assertDatabaseCount('mail_accounts', 0);
        $this->assertDatabaseCount('mail_messages', 0);
    }

    public function test_a_user_without_the_mail_module_is_blocked_on_the_web_route(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['modules' => ['dashboard']])->save();

        $this->actingAs($user)->get('/mail')->assertForbidden();
        $this->actingAs($user)->postJson('/mail/messages')->assertForbidden();
    }
}
