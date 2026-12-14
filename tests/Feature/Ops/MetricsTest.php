<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_is_disabled_without_a_token(): void
    {
        config(['ops.metrics_token' => '']);

        $this->get('/metrics')->assertNotFound();
    }

    public function test_it_rejects_a_wrong_token(): void
    {
        config(['ops.metrics_token' => 'secret']);

        $this->withToken('nope')->get('/metrics')->assertForbidden();
    }

    public function test_it_does_not_accept_credentials_in_urls(): void
    {
        config(['ops.metrics_token' => 'secret']);

        $this->get('/metrics?token=secret')->assertForbidden();
    }

    public function test_it_accepts_a_bearer_token(): void
    {
        config(['ops.metrics_token' => 'secret']);

        $this->withHeaders(['Authorization' => 'Bearer secret'])
            ->get('/metrics')
            ->assertOk()
            ->assertSee('ledgerline_up 1', false)
            ->assertSee('ledgerline_storage_bytes', false);
    }

    public function test_labelled_gauges_keep_numeric_values_and_only_declare_each_family_once(): void
    {
        config(['ops.metrics_token' => 'secret', 'app.version' => "v1\"\nexample"]);
        $response = $this->withToken('secret')->get('/metrics')->assertOk();
        $response->assertSee('ledgerline_storage_bytes{module="files"} 0', false)
            ->assertSee('ledgerline_storage_bytes{module="gallery"} 0', false)
            ->assertSee('ledgerline_build_info{version="v1\"\nexample"} 1', false)
            ->assertDontSee('secret', false);
        $this->assertSame(1, substr_count($response->getContent(), '# HELP ledgerline_storage_bytes '));
        $this->assertSame(1, substr_count($response->getContent(), '# TYPE ledgerline_storage_bytes gauge'));
    }
}
