<?php

declare(strict_types=1);

namespace Tests\Feature\Calendar;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CalendarSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_web_or_device_proxy_fetches_or_echoes_private_calendar_urls(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create());
        foreach (['calendar.ics-fetch', 'api.calendar.ics-fetch'] as $name) {
            $this->getJson(route($name, ['url' => 'https://example.com/private-feed.ics']))
                ->assertGone()->assertDontSee('private-feed');
        }
        Http::assertNothingSent();
    }
}
