<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\GalleryBlob;
use App\Models\User;
use App\Support\BlobRegistry;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class GalleryMultipartTest extends TestCase
{
    use RefreshDatabase;

    private const PART = 8388608;

    private const SIZE = self::PART + 262144;

    private ?MockHandler $mock = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Optional isolated S3 emulator. No deployment credentials are used.
        $endpoint = getenv('LEDGERLINE_TEST_S3_ENDPOINT');
        $config = [
            'driver' => 's3', 'key' => 'testing', 'secret' => 'testing',
            'region' => 'us-east-1', 'bucket' => 'll-uploads', 'root' => 'test-prefix',
            'use_path_style_endpoint' => true, 'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
        ];
        if ($endpoint) {
            $config['endpoint'] = $endpoint;
        } else {
            $config['handler'] = $this->mock = new MockHandler;
        }
        config(['files.disk' => 'multipart-test', 'filesystems.disks.multipart-test' => $config]);
    }

    public function test_two_parts_use_the_declared_padded_size_and_can_be_retried(): void
    {
        $owner = $this->signIn();
        $this->mock?->append(new Result(['UploadId' => 'session']), new Result(['ETag' => 'one']),
            new Result(['ETag' => 'two']), new Result, new Result(['ContentLength' => self::SIZE]));
        $init = $this->postJson('/gallery/upload/init', ['size' => self::SIZE])->assertOk()
            ->assertJsonPath('partSize', self::PART)->json();
        $token = $init['token'];
        $id = $init['id'];
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        [$state, $bytes] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        foreach ([4194304, 4194304, 10] as $n) {
            $tag = $n === 10 ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, str_repeat('x', $n), '', $tag);
            $bytes .= pack('V', strlen($cipher)).$cipher;
        }
        $bytes .= random_bytes(self::SIZE - strlen($bytes));
        $parts = [];
        foreach (str_split($bytes, self::PART) as $i => $body) {
            $chunk = UploadedFile::fake()->createWithContent('chunk', $body);
            $parts[] = $this->post('/api/v1/gallery/upload/part', ['token' => $token, 'part' => $i + 1, 'chunk' => $chunk],
                ['Accept' => 'application/json'])->assertOk()->json();
        }
        // Switch back from the token guard to the original browser session.
        $this->actingAs($owner, 'web');
        foreach ([[$parts[0]], [$parts[0], $parts[0]]] as $bad) {
            $this->postJson('/gallery/upload/complete', ['token' => $token, 'parts' => $bad])->assertUnprocessable();
        }
        $payload = ['token' => $token, 'parts' => array_reverse($parts)];
        $owner->forceFill(['gallery_quota_mb' => 8])->save();
        $this->postJson('/gallery/upload/complete', $payload)->assertStatus(413);
        $this->assertDatabaseCount('gallery_blobs', 0);
        $owner->forceFill(['gallery_quota_mb' => 9])->save();
        $this->postJson('/gallery/upload/complete', $payload)->assertCreated()->assertJsonPath('id', $id);
        $this->postJson('/api/v1/gallery/upload/complete', $payload)->assertCreated()->assertJsonPath('id', $id);
        $this->actingAs($owner, 'web')->postJson('/gallery/upload/abort', ['token' => $token])->assertOk();
        $this->assertDatabaseHas('gallery_blobs', ['blob' => $id, 'size' => self::SIZE, 'user_id' => $owner->id]);
        $this->assertSame(0, GalleryBlob::findOrFail($id)->created_at->minute);
        if (! $this->mock) {
            $disk = Storage::disk('multipart-test');
            $this->assertSame(hash('sha256', $bytes), hash('sha256', $disk->get('gallery/'.$id)));
            $disk->delete('gallery/'.$id);
        }
    }

    public function test_bad_parts_scope_and_abort_do_not_register_a_blob(): void
    {
        $owner = $this->signIn();
        $this->mock?->append(new Result(['UploadId' => 'session']), new Result);
        $this->postJson('/gallery/upload/init', ['size' => 1001])->assertUnprocessable();
        $this->postJson('/gallery/upload/init', ['size' => 1024, 'name' => 'private.jpg'])->assertUnprocessable();
        $token = $this->postJson('/gallery/upload/init', ['size' => 1024])->assertOk()->json('token');
        $payload = ['token' => $token, 'parts' => [['part' => 1, 'etag' => 'one']]];
        $this->postJson('/files/upload/complete', $payload)->assertNotFound();
        $this->actingAs(User::factory()->create())->postJson('/gallery/upload/abort', ['token' => $token])->assertNotFound();
        $this->postJson('/gallery/upload/complete', $payload)->assertNotFound();
        $this->actingAs($owner);
        foreach ([[1, 'chunk', 1024], [1, 'chunk', 1023], [2, 'chunk', 1024], [1, 'private.jpg', 1024]] as [$part, $name, $n]) {
            $chunk = UploadedFile::fake()->createWithContent($name, str_repeat('x', $n));
            $this->postJson('/gallery/upload/part', compact('token', 'part', 'chunk'))->assertUnprocessable();
        }
        $this->postJson('/gallery/upload/abort', ['token' => $token])->assertOk();
        $this->postJson('/gallery/upload/abort', ['token' => $token])->assertOk();
        $this->postJson('/gallery/upload/complete', $payload)->assertNotFound();
        $this->assertDatabaseCount('gallery_blobs', 0);
    }

    public function test_short_object_is_deleted_and_never_charged_to_the_owner(): void
    {
        if (! $this->mock) {
            $this->markTestSkipped('Requires a simulated storage fault.');
        }
        $this->signIn();
        $this->mock->append(new Result(['UploadId' => 'session']), new Result, new Result(['ContentLength' => 1000]), new Result);
        $token = $this->postJson('/gallery/upload/init', ['size' => 1024])->assertOk()->json('token');
        $this->postJson('/gallery/upload/complete', ['token' => $token, 'parts' => [['part' => 1, 'etag' => 'one']]])
            ->assertStatus(502);
        $this->assertSame('DeleteObject', $this->mock->getLastCommand()->getName());
        $this->assertDatabaseCount('gallery_blobs', 0);
    }

    public function test_batch_read_uses_one_bounded_storage_request_per_owned_blob(): void
    {
        if (! $this->mock) {
            $this->markTestSkipped('Requires a simulated storage download.');
        }
        $owner = $this->signIn();
        $id = (string) Str::uuid();
        GalleryBlob::create(['blob' => $id, 'user_id' => $owner->id, 'size' => 3]);
        $this->mock->append(function (CommandInterface $command) use ($id): Result {
            $this->assertSame('GetObject', $command->getName());
            $this->assertSame('test-prefix/gallery/'.$id, $command['Key']);
            $this->assertSame('bytes=0-3', $command['Range']);

            return new Result(['Body' => Utils::streamFor('abc')]);
        });

        $response = $this->postJson('/gallery/raw-batch', ['blobs' => [$id]])->assertOk();
        $this->assertSame(pack('V', strlen($id)).$id.pack('V', 3).'abc', $response->streamedContent());
    }

    public function test_scheduled_sweep_aborts_only_aged_uploads_in_the_owned_blob_prefix(): void
    {
        if (! $this->mock) {
            $this->markTestSkipped('Requires a simulated storage listing.');
        }
        $this->freezeTime();
        $old = now()->subHours(25)->toDateTimeImmutable();
        $fresh = now()->subHour()->toDateTimeImmutable();
        $eligible = 'test-prefix/gallery/'.Str::uuid();
        $this->mock->append(
            new Result(['Uploads' => [
                ['Key' => 'different/gallery/'.Str::uuid(), 'UploadId' => 'foreign', 'Initiated' => $old],
                ['Key' => 'test-prefix/gallery/another/app/'.Str::uuid(), 'UploadId' => 'nested', 'Initiated' => $old],
                ['Key' => 'test-prefix/gallery/'.Str::uuid(), 'UploadId' => 'fresh', 'Initiated' => $fresh],
                ['Key' => $eligible, 'UploadId' => 'aged', 'Initiated' => $old],
            ]]),
            function (CommandInterface $command) use ($eligible): Result {
                $this->assertSame('AbortMultipartUpload', $command->getName());
                $this->assertSame($eligible, $command['Key']);
                $this->assertSame('aged', $command['UploadId']);

                return new Result;
            },
        );
        foreach (array_slice(BlobRegistry::modules(), 1) as $module) {
            $this->mock->append(function (CommandInterface $command) use ($module): Result {
                $this->assertSame('ListMultipartUploads', $command->getName());
                $this->assertSame('test-prefix/'.$module.'/', $command['Prefix']);

                return new Result;
            });
        }

        $this->artisan('blobs:sweep-multipart')->expectsOutput('Aborted 1 expired multipart upload(s).')->assertSuccessful();
    }

    public function test_disabled_modules_cannot_start_or_continue_multipart_uploads(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user', 'modules' => ['notes']]));
        foreach (['/files', '/gallery', '/api/v1/gallery', '/api/v1/files'] as $url) {
            foreach (['init', 'part', 'complete', 'abort'] as $verb) {
                $this->postJson($url.'/upload/'.$verb)->assertForbidden();
            }
        }
    }
}
