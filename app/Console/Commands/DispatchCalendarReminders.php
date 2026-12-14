<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\AppSettings;
use App\Models\CalendarReminder;
use App\Services\Notifications\ChannelNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fires due calendar reminders. Zero-knowledge: the queued rows carry only an
 * opaque event id + an absolute fire time (no title/content), so the pushed
 * notification is GENERIC — the server never learns what the reminder is for.
 * `desktop` records the per-user in-app bell; `ntfy` (if the workspace configured
 * it) is the works-when-closed phone push. Delivered rows are pruned after a week.
 */
class DispatchCalendarReminders extends Command
{
    protected $signature = 'calendar:dispatch-reminders';

    protected $description = 'Push generic notifications for due calendar reminders';

    public function handle(ChannelNotifier $notifier): int
    {
        $now = Carbon::now();

        $due = CalendarReminder::query()
            ->whereNull('delivered_at')
            ->where('remind_at', '<=', $now)
            ->orderBy('remind_at')
            ->limit(500)
            ->get();

        $failed = 0;
        $partial = 0;
        foreach ($due as $reminder) {
            try {
                // Commit the required in-app delivery and its acknowledgement
                // together. Overlapping workers must not create another bell.
                $sent = DB::transaction(function () use ($reminder, $now): bool {
                    $pending = CalendarReminder::query()->whereKey($reminder->getKey())
                        ->whereNull('delivered_at')->lockForUpdate()->first();
                    if ($pending === null) {
                        return false;
                    }
                    $note = AppNotification::create([
                        'user_id' => $pending->user_id, 'category' => 'calendar', 'level' => 'info',
                        'title' => 'Calendar reminder', 'body' => 'You have an upcoming event.',
                    ]);
                    if (! $note->exists || ! $pending->forceFill(['delivered_at' => $now])->save()) {
                        throw new \RuntimeException('Calendar delivery failed');
                    }

                    return true;
                });
            } catch (\Throwable $e) {
                $failed++;
                logger()->warning('Calendar delivery pending', ['error' => $e::class]);

                continue;
            }
            if (! $sent) {
                continue;
            }
            try {
                $settings = AppSettings::current();
                if ($settings->ntfy_enabled) {
                    $notifier->ntfy($settings, 'Calendar reminder', 'You have an upcoming event.', ['click' => route('calendar.index')]);
                }
            } catch (\Throwable $e) {
                $partial++;
                logger()->warning('Calendar desktop delivered, push failed', ['error' => $e::class]);
            }
        }

        // Prune delivered rows older than a week (append-only queue, not history).
        CalendarReminder::query()
            ->whereNotNull('delivered_at')
            ->where('delivered_at', '<', $now->copy()->subDays(7))
            ->delete();

        $this->info("Calendar reminders pending: {$failed}, partial: {$partial}.");

        return $failed > 0 || $partial > 0 ? self::FAILURE : self::SUCCESS;
    }
}
