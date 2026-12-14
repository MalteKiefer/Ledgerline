<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MailImportTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function payload(string $ciphertext): array
    {
        return [
            'file' => UploadedFile::fake()->createWithContent('sealed.bin', $ciphertext),
            'sealed_key' => json_encode([
                'suite' => 1,
                'epk' => base64_encode(random_bytes(32)),
                'kem_ct' => base64_encode(random_bytes(1088)),
                'c' => base64_encode(random_bytes(48)),
                'n' => base64_encode(random_bytes(24)),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'dedup' => str_repeat('b', 64),
        ];
    }

    public function test_owner_can_import_retry_and_read_immutable_ciphertext(): void
    {
        $disk = Storage::fake(config('files.disk'));
        $owner = $this->signIn();
        $bytes = random_bytes(24).pack('V', 128).random_bytes(128);
        $payload = $this->payload($bytes);
        $id = $this->post('/mail/messages', $payload, ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('duplicate', false)->json('id');
        $this->post('/mail/messages', $this->payload(random_bytes(24).pack('V', 40).random_bytes(40)))
            ->assertOk()->assertJson(['id' => $id, 'duplicate' => true]);
        $this->assertSame($bytes, $disk->get('mail/'.$id));
        $this->assertDatabaseCount('mail_blobs', 1);
        $this->assertDatabaseCount('mail_messages', 1);
        $this->assertDatabaseCount('mail_accounts', 0);
        $this->assertDatabaseHas('mail_messages', [
            'id' => $id, 'user_id' => $owner->id, 'account_id' => null,
            'content_hash' => $payload['dedup'], 'sealed_key' => $payload['sealed_key'],
        ]);
        $this->get('/mail/raw/'.$id)->assertOk();
        $disk->delete('mail/'.$id);
        $this->post('/mail/messages', $this->payload($bytes))->assertConflict();
        $disk->put('mail/'.$id, $bytes);
        $this->actingAs(User::factory()->create())->get('/mail/raw/'.$id)->assertNotFound();
    }

    public function test_device_import_requires_a_framed_ciphertext_and_hybrid_wrapped_key(): void
    {
        $disk = Storage::fake(config('files.disk'));
        $owner = User::factory()->create();
        $this->withToken($owner->createToken('device', ['device'])->plainTextToken)
            ->withHeader('Accept', 'application/json');
        $url = '/api/v1/mail/messages';
        $bytes = random_bytes(24).pack('V', 48).random_bytes(48);
        $this->post($url, $this->payload(str_repeat('Subject: plaintext', 5)))->assertUnprocessable();
        $this->post($url, $this->payload(substr($bytes, 0, -1)))->assertUnprocessable();
        $this->post($url, ['sealed_key' => '{}'] + $this->payload($bytes))->assertUnprocessable();
        $this->post($url, ['raw_b64' => 'plaintext'] + $this->payload($bytes))->assertUnprocessable();
        $this->assertDatabaseCount('mail_messages', 0);
        $this->assertDatabaseCount('mail_blobs', 0);
        $this->assertSame([], $disk->allFiles('mail'));
        $this->post($url, $this->payload($bytes))->assertCreated();
    }
}
