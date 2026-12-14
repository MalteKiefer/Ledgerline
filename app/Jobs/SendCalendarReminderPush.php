<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AppSettings;
use App\Models\CalendarReminder;
use App\Services\Notifications\ChannelNotifier;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

final class SendCalendarReminderPush implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 30;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $reminderId) {}

    public function uniqueId(): string
    {
        return (string) $this->reminderId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(ChannelNotifier $notifier): void
    {
        $reminder = CalendarReminder::query()->whereKey($this->reminderId)->where('push_pending', true)->first();
        if ($reminder === null) {
            return;
        }

        try {
            $settings = AppSettings::current();
            if ($settings->ntfy_enabled) {
                $notifier->ntfy($settings, 'Calendar reminder', 'You have an upcoming event.', ['click' => route('calendar.index')]);
            }
        } catch (Throwable $e) {
            throw new RuntimeException('Calendar push failed ('.class_basename($e).').');
        }
        $this->clearPending();
    }

    public function failed(?Throwable $error): void
    {
        // The worker has exhausted its retries. Keep the existing in-app bell
        // and make the final failure visible in queue logs and metrics.
        $this->clearPending();
        logger()->warning('Calendar in-app reminder delivered, push retries exhausted', ['error' => $error === null ? null : $error::class]);
    }

    private function clearPending(): void
    {
        CalendarReminder::query()->whereKey($this->reminderId)->update(['push_pending' => false]);
    }
}
