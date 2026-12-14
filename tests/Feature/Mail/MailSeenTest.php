<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Models\MailMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MailSeenTest extends TestCase
{
    use RefreshDatabase;

    public function test_plaintext_status_is_neither_exposed_nor_writable(): void
    {
        $user = $this->signIn();
        $message = MailMessage::forceCreate([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'folder' => 'INBOX',
            'seen' => true,
            'content_hash' => hash('sha256', Str::uuid()->toString()),
            'size' => 3,
            'sealed_key' => '{}',
        ]);
        $this->assertArrayNotHasKey('seen', $message->refresh()->toArray());

        foreach (['/mail/messages', '/api/v1/mail/messages'] as $url) {
            $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $message->id)
                ->assertJsonMissingPath('data.0.seen');
            $this->postJson($url.'/seen', ['ids' => [$message->id], 'seen' => false])->assertNotFound();
        }
        $this->assertDatabaseHas('mail_messages', ['id' => $message->id, 'seen' => true]);
    }

    public function test_sealed_status_is_owner_scoped_versioned_and_gated_by_mail(): void
    {
        $this->signIn();
        $payload = ['ciphertext' => self::sealed('opaque-mail-state'), 'version' => 0];
        $this->putJson('/store/mailstate', ['version' => 0, 'read' => []])->assertUnprocessable();
        $this->putJson('/store/mailstate', $payload)->assertOk()->assertJsonPath('version', 1);
        $this->putJson('/api/v1/store/mailstate', $payload)->assertConflict();
        $this->getJson('/api/v1/store/mailstate')->assertOk()->assertJsonPath('ciphertext', $payload['ciphertext']);

        $this->actingAs(User::factory()->create())->getJson('/store/mailstate')
            ->assertOk()->assertJson(['ciphertext' => null, 'version' => 0]);
        $restricted = User::factory()->create(['role' => 'user', 'modules' => ['notes']]);
        $this->actingAs($restricted, 'web')->getJson('/store/mailstate')->assertForbidden();
        $this->putJson('/store/mailstate', $payload)->assertForbidden();
    }

    public function test_api_token_cannot_bypass_mail_module_gate(): void
    {
        $restricted = User::factory()->create(['role' => 'user', 'modules' => ['notes']]);
        $this->withToken($restricted->createToken('test', ['device'])->plainTextToken)
            ->putJson('/api/v1/store/mailstate', ['ciphertext' => self::sealed('opaque-mail-state'), 'version' => 0])
            ->assertForbidden();
    }
}
