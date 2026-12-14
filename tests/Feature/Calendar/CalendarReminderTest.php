<?php

declare(strict_types=1);

namespace Tests\Feature\Calendar;

use App\Console\Commands\DispatchCalendarReminders;
use App\Models\AppNotification;
use App\Models\CalendarReminder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class CalendarReminderTest extends TestCase
{
    use RefreshDatabase;

    private function reminder(User $user, string $eventId, Carbon $at, ?Carbon $delivered = null): CalendarReminder
    {
        $r = new CalendarReminder(['event_id' => $eventId, 'remind_at' => $at]);
        $r->user_id = $user->id; // user_id is not fillable (AssignsOwner); set directly
        $r->delivered_at = $delivered;
        $r->save();

        return $r;
    }

    public function test_put_replaces_future_undelivered_reminders_owner_scoped(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->putJson('/store/calendar', ['version' => 0, 'ciphertext' => self::sealed('calendar')])->assertOk();
        $future = Carbon::now()->addHour()->utc()->format('Y-m-d\TH:i:00.000\Z');
        $past = Carbon::now()->subHour()->utc()->format('Y-m-d\TH:i:00.000\Z');

        $this->actingAs($user)->putJson('/calendar/reminders', ['version' => 1, 'reminders' => [
            ['event_id' => 'e1', 'recurrence_id' => '2026-08-05', 'remind_at' => $future],
        ]])->assertUnprocessable();
        $this->actingAs($user)->putJson('/calendar/reminders', ['version' => 1, 'reminders' => [
            ['remind_at' => $future],
            ['remind_at' => $past], // past → ignored
        ]])->assertOk()->assertJson(['count' => 1]);

        $id = CalendarReminder::query()->where('user_id', $user->id)->sole()->event_id;
        $this->assertTrue(Str::isUuid($id));

        // A second PUT replaces the future set.
        $this->actingAs($user)->putJson('/calendar/reminders', ['version' => 1, 'reminders' => [
            ['remind_at' => $future],
        ]])->assertOk()->assertJson(['count' => 1]);

        $this->assertDatabaseMissing('calendar_reminders', ['event_id' => $id]);
        $this->assertDatabaseHas('calendar_reminders', ['user_id' => $user->id, 'recurrence_id' => null]);
    }

    public function test_empty_set_clears_reminders(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->putJson('/store/calendar', ['version' => 0, 'ciphertext' => self::sealed('calendar')])->assertOk();
        $this->reminder($user, 'e1', Carbon::now()->addHour());

        $this->actingAs($user)->putJson('/calendar/reminders', ['version' => 1, 'reminders' => []])->assertOk()->assertJson(['count' => 0]);
        $this->putJson('/store/calendar', ['version' => 1, 'ciphertext' => self::sealed('disabled')])->assertOk();
        $this->putJson('/calendar/reminders', ['version' => 1, 'reminders' => [
            ['remind_at' => Carbon::now()->addHour()->utc()->format('Y-m-d\TH:i:00.000\Z')],
        ]])->assertConflict();
        $this->assertDatabaseCount('calendar_reminders', 0);
    }

    public function test_dispatch_pushes_due_reminders_and_marks_delivered(): void
    {
        $user = User::factory()->create();
        $due = $this->reminder($user, 'e1', Carbon::now()->subMinute());
        $notYet = $this->reminder($user, 'e2', Carbon::now()->addHour());

        $this->artisan(DispatchCalendarReminders::class)->assertSuccessful();

        $this->assertNotNull($due->fresh()->delivered_at);
        $this->assertNull($notYet->fresh()->delivered_at);
        // A generic in-app bell notification was recorded (no event content).
        $this->assertDatabaseHas('app_notifications', ['user_id' => $user->id, 'category' => 'calendar']);
        $note = AppNotification::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($note);
        $this->assertSame('Calendar reminder', $note->title);
    }
}
