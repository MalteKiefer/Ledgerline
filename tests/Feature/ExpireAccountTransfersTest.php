<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AccountTransferObject;
use App\Models\AccountTransferRun;
use App\Models\FileBlob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ExpireAccountTransfersTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_later_cleanup_failure_keeps_only_the_remaining_reservations(): void
    {
        $disk = Storage::fake(config('files.disk'));
        $owner = User::factory()->create();
        $run = AccountTransferRun::create([
            'id' => (string) Str::uuid(), 'user_id' => $owner->id, 'expires_at' => now()->subMinute(),
        ]);
        for ($i = 1; $i <= 101; $i++) {
            $blob = sprintf('00000000-0000-4000-8000-%012x', $i);
            AccountTransferObject::create([
                'blob' => $blob, 'run_id' => $run->id, 'module' => 'files', 'ready' => true, 'size' => 6,
            ]);
            $disk->put('files/'.$blob, 'sealed');
        }
        $owned = '00000000-0000-4000-8000-000000000065';
        FileBlob::create(['blob' => $owned, 'user_id' => $owner->id, 'size' => 6, 'created_at' => now()]);

        $this->artisan('account-transfer:expire')->assertFailed();
        $this->assertDatabaseCount('account_transfer_runs', 1);
        $this->assertDatabaseCount('account_transfer_objects', 1);
        $this->assertSame(['files/'.$owned], $disk->allFiles('files'));
        $this->assertDatabaseHas('file_blobs', ['blob' => $owned]);

        FileBlob::query()->whereKey($owned)->delete();
        $this->artisan('account-transfer:expire')->assertSuccessful();
        $this->assertDatabaseCount('account_transfer_runs', 0);
        $this->assertDatabaseCount('account_transfer_objects', 0);
        $disk->assertMissing('files/'.$owned);
    }
}
