<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Models\MailAccount;
use App\Models\MailLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MailLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_sync_logs_are_not_exposed(): void
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        MailLog::query()->create([
            'account_id' => $account->id, 'user_id' => $user->id,
            'level' => 'warn', 'event' => 'chunk_ingested', 'message' => 'legacy-canary', 'created_at' => now(),
        ]);

        $this->actingAs($user)
            ->getJson("/api/v1/mail/accounts/{$account->id}/logs")
            ->assertNotFound()->assertDontSee('legacy-canary');
    }

    public function test_prune_removes_old_lines_only(): void
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        MailLog::query()->create([
            'account_id' => $account->id, 'user_id' => $user->id,
            'level' => 'info', 'event' => 'recent', 'created_at' => now(),
        ]);
        MailLog::query()->create([
            'account_id' => $account->id, 'user_id' => $user->id,
            'level' => 'info', 'event' => 'old', 'created_at' => now()->subDays(90),
        ]);

        $this->artisan('mail-logs:prune')->assertSuccessful();

        $this->assertSame(1, MailLog::query()->count());
        $this->assertSame('recent', MailLog::query()->firstOrFail()->event);
    }
}
