<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class InvoiceMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_server_side_invoice_mail_on_web_or_mobile(): void
    {
        $this->postJson('/api/v1/invoices/send')->assertUnauthorized();
        $user = User::factory()->create();
        $token = $user->createToken('phone', ['device'])->plainTextToken;
        $this->withToken($token)->postJson('/api/v1/invoices/send')->assertGone();
        $this->postJson('/api/v1/invoices/mail-test')->assertGone();

        $this->actingAs($user)->post('/invoices/send', [
            'to' => 'a@b.test', 'pdf' => UploadedFile::fake()->createWithContent('inv.pdf', '%PDF-1.4 test'),
        ])->assertGone();
        $this->postJson('/invoices/mail-test')->assertGone();
    }

    public function test_blocked_when_finance_module_disabled(): void
    {
        $user = User::factory()->create(['role' => 'user', 'modules' => ['notes']]);
        $this->actingAs($user)->post('/invoices/send')->assertForbidden();
    }
}
