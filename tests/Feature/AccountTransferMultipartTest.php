<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vault;
use App\Support\AccountTransferMultipart;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class AccountTransferMultipartTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_multipart_object_never_enters_ownership_while_uploading(): void
    {
        $endpoint = getenv('LEDGERLINE_TEST_S3_ENDPOINT');
        $bucket = $endpoint ? null : new MockHandler;
        $name = 'transfer-fixture-'.bin2hex(random_bytes(6));
        config([
            'files.disk' => 'transfer-test',
            'filesystems.disks.transfer-test' => [
                'driver' => 's3', 'key' => 'testing', 'secret' => 'testing', 'region' => 'us-east-1', 'bucket' => $name,
                'root' => 'isolation', 'use_path_style_endpoint' => true, 'request_checksum_calculation' => 'when_required',
            ] + ($endpoint ? ['endpoint' => $endpoint] : ['handler' => $bucket]),
        ]);
        if ($endpoint) {
            $this->assertSame('127.0.0.1', parse_url($endpoint, PHP_URL_HOST));
            $disk = Storage::disk('transfer-test');
            $this->assertInstanceOf(AwsS3V3Adapter::class, $disk);
            $disk->getClient()->createBucket(['Bucket' => $name]);
        }
        $owner = User::factory()->admin()->create();
        Vault::forceCreate([
            'user_id' => $owner->id, 'salt' => base64_encode(str_repeat('s', 16)), 'kdf_ops' => 3, 'kdf_mem' => 67108864,
            'wrapped_vault_key' => base64_encode(str_repeat('w', 48)), 'wrap_nonce' => base64_encode(str_repeat('n', 24)),
            'wrapped_vault_key_recovery' => base64_encode(str_repeat('r', 48)), 'recovery_nonce' => base64_encode(str_repeat('r', 24)),
        ]);
        $this->actingAs($owner);
        $this->getJson(route('account.transfer.snapshot'))->assertOk()
            ->assertJsonPath('limits.archive_bytes', 16 * 1024 ** 3)->assertJsonPath('limits.multipart', true);
        $run = $this->postJson(route('account.transfer.begin'), ['current_password' => 'password'])->assertCreated()->json('id');
        $bytes = AccountTransferMultipart::PART_BYTES;
        $size = $bytes + 40;
        $owner->forceFill(['files_quota_mb' => 8])->save();
        $this->postJson(route('account.transfer.multipart.begin', [$run, 'files']), ['size' => $size])->assertStatus(413);
        $this->assertDatabaseCount('account_transfer_objects', 0);
        $owner->forceFill(['files_quota_mb' => 9])->save();
        $bucket?->append(new Result(['UploadId' => 'test-upload']));
        $blob = $this->postJson(route('account.transfer.multipart.begin', [$run, 'files']), ['size' => $size])
            ->assertCreated()->assertJsonPath('part_size', $bytes)->json('id');
        $this->assertDatabaseHas('account_transfer_objects', ['blob' => $blob, 'ready' => false]);
        $this->get(route('account.transfer.staged', [$run, $blob]))->assertNotFound();
        $path = route('account.transfer.multipart.part', [$run, $blob, 2]);
        $chunk = static fn (int $size): UploadedFile => UploadedFile::fake()->createWithContent('chunk', str_repeat('x', $size));
        $this->actingAs(User::factory()->admin()->create())
            ->post($path, ['chunk' => $chunk(40)], ['Accept' => 'application/json'])->assertNotFound();
        $this->actingAs($owner)->post($path, ['chunk' => $chunk(39)], ['Accept' => 'application/json'])->assertUnprocessable();
        $bucket?->append(function (CommandInterface $command) use ($blob): Result {
            $this->assertSame('UploadPart', $command->getName());
            $this->assertSame('isolation/files/'.$blob, $command['Key']);
            $this->assertSame(2, $command['PartNumber']);

            return new Result(['ETag' => 'part-two']);
        });
        $partTwo = $this->post($path, ['chunk' => $chunk(40)], ['Accept' => 'application/json'])->assertOk()->json();
        $framed = str_repeat('h', 24).pack('V', 4194304 + 17);
        $firstFile = UploadedFile::fake()->createWithContent('chunk', str_pad($framed, $bytes, 'c'));
        $bucket?->append(new Result(['ETag' => 'part-one']));
        $partOne = $this->post(route('account.transfer.multipart.part', [$run, $blob, 1]), ['chunk' => $firstFile], ['Accept' => 'application/json'])
            ->assertOk()->json();
        $complete = route('account.transfer.multipart.complete', [$run, $blob]);
        $this->postJson($complete, ['parts' => [$partTwo, $partOne]])->assertUnprocessable();
        $bucket?->append(new Result, new Result(['ContentLength' => $size]));
        $this->postJson($complete, ['parts' => [$partOne, $partTwo]])->assertCreated()->assertJsonPath('id', $blob);
        $this->postJson($complete, ['parts' => [$partOne, $partTwo]])->assertCreated();
        $this->assertDatabaseHas('account_transfer_objects', ['blob' => $blob, 'ready' => true]);
        $this->assertDatabaseCount('file_blobs', 0);
        if (isset($disk)) {
            $expected = hash('sha256', str_pad($framed, $bytes, 'c').str_repeat('x', 40));
            $this->assertSame($expected, hash('sha256', (string) $disk->get('files/'.$blob)));
            $disk->delete('files/'.$blob);
            $disk->getClient()->deleteBucket(['Bucket' => $name]);
        }
    }
}
