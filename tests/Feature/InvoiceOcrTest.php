<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class InvoiceOcrTest extends TestCase
{
    use RefreshDatabase;

    public function test_plaintext_receipt_processing_is_retired(): void
    {
        $this->postJson('/api/v1/invoices/ocr')->assertUnauthorized();
        $token = User::factory()->create()->createToken('phone', ['device'])->plainTextToken;
        $this->withToken($token)->post('/api/v1/invoices/ocr', [
            'file' => UploadedFile::fake()->create('receipt.pdf', 2, 'application/pdf'),
        ])->assertGone()->assertJsonPath('error', 'client_processing_required');
    }

    public function test_blocked_when_finance_module_disabled(): void
    {
        $user = User::factory()->create(['role' => 'user', 'modules' => ['notes']]);
        $this->withToken($user->createToken('phone', ['device'])->plainTextToken)
            ->postJson('/api/v1/invoices/ocr')->assertForbidden();
    }
}
