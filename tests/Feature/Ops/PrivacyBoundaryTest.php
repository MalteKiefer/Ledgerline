<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Models\AuditLog;
use App\Models\BlobAuditLog;
use App\Models\DeviceAccessLog;
use App\Models\ErrorEvent;
use App\Models\User;
use App\Support\BlobAudit;
use App\Support\DeviceAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class PrivacyBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private const CANARY = 'PlaintextCanary4937';

    public function test_raw_exceptions_never_reach_logs_error_events_or_the_http_response(): void
    {
        config(['app.debug' => true]);
        $logs = [];
        Log::listen(static function (MessageLogged $event) use (&$logs): void {
            $logs[] = [$event->message, $event->context];
        });
        Route::post('/api/test-error/{secret}', static function (Request $request): never {
            throw new RuntimeException('database error: '.$request->input('body'), previous: new RuntimeException(self::CANARY));
        });

        $this->postJson('/api/test-error/'.self::CANARY, ['body' => self::CANARY])
            ->assertStatus(500)->assertDontSee(self::CANARY);
        $this->assertNotEmpty($logs);
        $this->assertStringNotContainsString(self::CANARY, serialize($logs));
        $event = ErrorEvent::sole();
        $this->assertSame(RuntimeException::class, $event->exception);
        $this->assertStringNotContainsString(self::CANARY, $event->toJson());
        $this->assertNull($event->trace);
    }

    public function test_failed_forms_uploads_and_json_never_flash_request_payloads(): void
    {
        Route::middleware('web')->post('/test-validation', static function (Request $request): void {
            $request->validate(['required_field' => ['required']]);
        });
        $input = ['data' => ['body' => self::CANARY], 'passphrase' => self::CANARY, '_error_bag' => self::CANARY];
        $this->post('/test-validation', $input + ['file' => UploadedFile::fake()->createWithContent(self::CANARY.'.txt', self::CANARY)])
            ->assertRedirect()->assertSessionHasErrors('required_field')->assertSessionMissing('_old_input');
        $this->assertStringNotContainsString(self::CANARY, serialize(session()->all()));

        $this->postJson('/test-validation', $input)
            ->assertUnprocessable()->assertJsonValidationErrors('required_field')->assertDontSee(self::CANARY);
        $this->assertStringNotContainsString(self::CANARY, serialize(session()->all()));
    }

    public function test_previous_url_and_explicit_input_flash_cannot_persist_credentials(): void
    {
        Route::middleware('web')->get('/test-page', static fn () => response('ok'));
        Route::middleware('web')->get('/test-share/{token}', static fn () => response('ok'));
        Route::middleware('web')->post('/test-flash', static fn () => back()->withInput());

        $this->get('/test-page')->assertOk()->assertSessionHas('_previous.url', url('/test-page'));
        $this->get('/test-share/'.self::CANARY)->assertOk();
        $this->get('/test-page?token='.self::CANARY)->assertOk();
        $this->post('/test-flash', ['data' => self::CANARY])->assertSessionMissing('_old_input');
        $this->assertSame(url('/test-page'), session()->previousUrl());
        $this->assertStringNotContainsString(self::CANARY, serialize(session()->all()));
    }

    public function test_audit_and_device_trails_drop_arbitrary_metadata_and_headers(): void
    {
        $device = User::factory()->create()->createToken(self::CANARY, ['device']);
        $device->accessToken->forceFill(['install_id' => self::CANARY])->save();
        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$device->plainTextToken, 'User-Agent' => self::CANARY])->assertOk();
        $this->assertStringNotContainsString(self::CANARY, DeviceAccessLog::sole()->toJson());

        request()->headers->set('User-Agent', self::CANARY);
        DeviceAudit::record($device->accessToken, 'device.revoked', ['reason' => 'manual', 'body' => self::CANARY]);
        $audit = AuditLog::where('action', 'device.revoked')->sole();
        $this->assertSame('manual', $audit->meta['reason']);
        $this->assertStringNotContainsString(self::CANARY, $audit->toJson());

        BlobAudit::record('root_write', 'store:notes', ['meta' => [
            'version' => 1, 'body' => self::CANARY, 'missing' => [self::CANARY], 'counts' => [self::CANARY => 1],
        ]]);
        $blob = BlobAuditLog::sole();
        $this->assertSame(1, $blob->meta['version']);
        $this->assertStringNotContainsString(self::CANARY, $blob->toJson());
    }
}
