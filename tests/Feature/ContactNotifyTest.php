<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\UserSetting;
use App\Services\Notifications\ChannelNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ContactNotifyTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_save_persists_channels(): void
    {
        $user = $this->signIn();
        $this->put(route('settings.contacts.update'), [
            'birthday' => ['desktop', 'desktop'],
            'anniversary' => ['desktop'],
        ])->assertRedirect();

        $s = UserSetting::for($user->id);
        $this->assertSame(['desktop'], $s->contact_birthday_channels);
        $this->assertSame(['desktop'], $s->contact_anniversary_channels);
    }

    public function test_external_contact_channels_are_rejected(): void
    {
        $this->signIn();
        $this->put(route('settings.contacts.update'), [
            'birthday' => ['mail', 'ntfy'], 'anniversary' => ['webhook'],
        ])->assertSessionHasErrors(['birthday.0', 'birthday.1', 'anniversary.0']);
    }

    public function test_contact_notifications_never_relay_or_store_private_names(): void
    {
        $user = $this->signIn();
        UserSetting::for($user->id)->update(['contact_birthday_channels' => ['desktop', 'mail', 'ntfy']]);
        $mock = Mockery::mock(ChannelNotifier::class);
        $mock->shouldNotReceive('send');
        $this->app->instance(ChannelNotifier::class, $mock);
        foreach (['/contacts/notify', '/api/v1/contacts/notify'] as $path) {
            $this->postJson($path, ['kind' => 'birthday', 'title' => 'Birthday', 'body' => 'Private Name'])
                ->assertGone()->assertDontSee('Private Name');
        }
        $this->assertDatabaseMissing('app_notifications', ['body' => 'Private Name']);
    }
}
