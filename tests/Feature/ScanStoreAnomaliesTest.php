<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScanStoreAnomaliesTest extends TestCase
{
    use RefreshDatabase;

    private function write(User $user, string $module, int $version, int $count): void
    {
        $this->actingAs($user)->putJson(route('module-store.save', $module), [
            'ciphertext' => self::sealed(str_repeat('a', $count * 4096)),
            'version' => $version,
        ])->assertOk();
    }

    public function test_it_flags_a_size_regression_between_versions(): void
    {
        $user = User::factory()->create();
        $this->write($user, 'notes', 0, 5);
        $this->write($user, 'notes', 1, 6);
        $this->write($user, 'notes', 2, 4);

        $this->artisan('store:anomaly-scan', ['--since' => '24h'])->assertSuccessful();

        $reg = AuditLog::where('action', 'store.size_regression')->get();
        $this->assertCount(1, $reg);
        $this->assertSame('store:notes', $reg[0]->meta['module']);
        $this->assertSame(strlen(self::sealed(str_repeat('a', 6 * 4096))), $reg[0]->meta['from_bytes']);
        $this->assertSame(strlen(self::sealed(str_repeat('a', 4 * 4096))), $reg[0]->meta['to_bytes']);
        $this->assertSame($user->id, $reg[0]->user_id);
    }

    public function test_a_pure_growth_history_flags_nothing(): void
    {
        $user = User::factory()->create();
        $this->write($user, 'notes', 0, 1);
        $this->write($user, 'notes', 1, 3);
        $this->write($user, 'notes', 2, 3);

        $this->artisan('store:anomaly-scan')->assertSuccessful();
        $this->assertSame(0, AuditLog::where('action', 'store.size_regression')->count());
    }

    public function test_it_is_idempotent_and_does_not_double_record(): void
    {
        $user = User::factory()->create();
        $this->write($user, 'notes', 0, 5);
        $this->write($user, 'notes', 1, 2);

        $this->artisan('store:anomaly-scan')->assertSuccessful();
        $this->artisan('store:anomaly-scan')->assertSuccessful();

        $this->assertSame(1, AuditLog::where('action', 'store.size_regression')->count());
    }

    public function test_dry_run_reports_without_recording(): void
    {
        $user = User::factory()->create();
        $this->write($user, 'notes', 0, 5);
        $this->write($user, 'notes', 1, 1);

        $this->artisan('store:anomaly-scan', ['--dry' => true])->assertSuccessful();
        $this->assertSame(0, AuditLog::where('action', 'store.size_regression')->count());
    }
}
