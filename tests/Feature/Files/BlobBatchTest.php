<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Models\GalleryBlob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BlobBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_batch_omits_incomplete_frames_and_preserves_owned_objects_in_order(): void
    {
        config(['files.disk' => 'files']);
        $disk = Storage::fake('files');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $ids = array_map(static fn (): string => (string) Str::uuid(), range(0, 5));
        foreach ([
            [$owner, 'first', 5],
            [$owner, null, 5],
            [$owner, 'short', 8],
            [$other, 'secret', 6],
            [$owner, 'second', 6],
            [$owner, 'over-budget', 8 * 1024 * 1024 + 1],
        ] as $i => [$user, $data, $bytes]) {
            GalleryBlob::create(['blob' => $ids[$i], 'user_id' => $user->id, 'size' => $bytes]);
            if (is_string($data)) {
                $disk->put('gallery/'.$ids[$i], $data);
            }
        }

        $response = $this->actingAs($owner)->postJson('/gallery/raw-batch', ['blobs' => $ids])->assertOk();
        $frame = static fn (string $id, string $data): string => pack('V', strlen($id)).$id.pack('V', strlen($data)).$data;
        $this->assertSame($frame($ids[0], 'first').$frame($ids[4], 'second'), $response->streamedContent());
    }
}
