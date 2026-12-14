<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MailAccountApiTest extends TestCase
{
    use RefreshDatabase;

    private function bearer(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('device')->plainTextToken];
    }

    private function makeMessage(MailAccount $account, string $hash, ?string $folder = null): MailMessage
    {
        $message = new MailMessage([
            'id' => (string) Str::uuid(),
            'account_id' => $account->id,
            'folder' => $folder ?? 'INBOX',
            'content_hash' => $hash,
            'size' => 2048,
            'sealed_key' => '{"suite":1,"epk":"x","kem_ct":"x","c":"x","n":"x"}',
            'created_at' => now(),
        ]);
        $message->user_id = $account->user_id;
        $message->save();

        return $message;
    }

    public function test_messages_ledger_returns_rows_with_no_content(): void
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        $message = $this->makeMessage($account, 'hash-1', 'INBOX');

        $response = $this->withHeaders($this->bearer($user))
            ->getJson('/api/v1/mail/messages')
            ->assertOk();

        $response->assertJsonPath('data.0.id', $message->id);
        $response->assertJsonPath('data.0.account_id', $account->id);
        $response->assertJsonPath('data.0.folder', 'INBOX');
        $response->assertJsonPath('data.0.size', 2048);
        $response->assertJsonPath('data.0.sealed_key', '{"suite":1,"epk":"x","kem_ct":"x","c":"x","n":"x"}');
        $response->assertJsonStructure(['data' => [['id', 'account_id', 'folder', 'size', 'created_at', 'sealed_key']], 'meta']);

        // No content field of any kind — the server never sees plaintext.
        $response->assertJsonMissingPath('data.0.subject');
        $response->assertJsonMissingPath('data.0.from');
        $response->assertJsonMissingPath('data.0.body');
    }

    public function test_messages_ledger_is_owner_scoped(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $ownerAccount = MailAccount::factory()->create(['user_id' => $owner->id]);
        $otherAccount = MailAccount::factory()->create(['user_id' => $other->id]);
        $this->makeMessage($ownerAccount, 'owner-hash');
        $this->makeMessage($otherAccount, 'other-hash');

        $response = $this->withHeaders($this->bearer($owner))
            ->getJson('/api/v1/mail/messages')
            ->assertOk();

        $this->assertCount(1, $response->json('data'));
        $response->assertJsonPath('data.0.account_id', $ownerAccount->id);
    }

    public function test_messages_ledger_can_be_filtered_by_account(): void
    {
        $user = User::factory()->create();
        $accountA = MailAccount::factory()->create(['user_id' => $user->id]);
        $accountB = MailAccount::factory()->create(['user_id' => $user->id]);
        $this->makeMessage($accountA, 'a-hash');
        $this->makeMessage($accountB, 'b-hash');

        $response = $this->withHeaders($this->bearer($user))
            ->getJson("/api/v1/mail/messages?account_id={$accountA->id}")
            ->assertOk();

        $this->assertCount(1, $response->json('data'));
        $response->assertJsonPath('data.0.account_id', $accountA->id);
    }

    public function test_mail_module_is_required_to_list_and_import_messages(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['modules' => ['dashboard']])->save();
        $this->withHeaders($this->bearer($user))->getJson('/api/v1/mail/messages')->assertForbidden();
        $this->withHeaders($this->bearer($user))->postJson('/api/v1/mail/messages')->assertForbidden();
    }
}
