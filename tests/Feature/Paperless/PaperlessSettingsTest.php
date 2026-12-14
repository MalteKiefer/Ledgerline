<?php

declare(strict_types=1);

namespace Tests\Feature\Paperless;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaperlessSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_and_transfers_are_retired(): void
    {
        $this->signIn();
        Http::fake();
        $this->get(route('settings.paperless.edit'))->assertGone();
        $this->putJson(route('settings.paperless.update'), ['paperless_enabled' => true])->assertGone();
        $this->postJson(route('settings.paperless.test'))->assertGone();
        $this->postJson(route('settings.paperless.sync'))->assertGone();
        $this->getJson(route('paperless.terms'))->assertGone();
        $this->postJson(route('paperless.terms.create'))->assertGone();
        $this->postJson(route('paperless.documents'))->assertGone();
        Http::assertNothingSent();
    }
}
