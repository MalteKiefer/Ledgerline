<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GalleryProcessTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_use_retired_endpoints(): void
    {
        $this->post(route('gallery.process'))->assertRedirect(route('login'));
        $this->post(route('gallery.embed-text'))->assertRedirect(route('login'));
        $this->getJson('/api/v1/gallery/reverse')->assertUnauthorized();
        $this->getJson('/api/v1/maps/route')->assertUnauthorized();
        $this->getJson('/maps/resolve')->assertRedirect(route('login'));
    }

    public function test_web_does_not_process_media_or_locations(): void
    {
        $this->actingAs(User::factory()->create());
        $this->assertClientOnly('');
        $this->getJson('/calendar/geocode?q=home')->assertGone();
    }

    public function test_device_api_does_not_process_media_or_locations(): void
    {
        $token = User::factory()->create()->createToken('cli', ['device'])->plainTextToken;
        $this->withToken($token);
        $this->assertClientOnly('/api/v1');
        $this->getJson('/api/v1/gallery/reverse?lat=52&lng=13')->assertGone();
    }

    private function assertClientOnly(string $prefix): void
    {
        Http::fake();
        config(['gallery.ml_enabled' => true, 'gallery.face_enabled' => true, 'gallery.geocode_on_upload' => true]);
        foreach (['process', 'analyze'] as $action) {
            $this->postJson("$prefix/gallery/$action", ['file' => UploadedFile::fake()->create('photo.jpg', 10, 'image/jpeg')])
                ->assertGone()->assertJson(['error' => 'client_processing_required']);
        }
        $this->postJson("$prefix/gallery/embed-text", ['q' => 'private'])->assertGone();
        $this->getJson("$prefix/gallery/geocode?q=home")->assertGone();
        $this->getJson("$prefix/maps/route?points=52,13;53,14")->assertGone();
        $this->getJson("$prefix/maps/resolve?url=https://maps.app.goo.gl/abcd")->assertGone();
        Http::assertNothingSent();
    }
}
