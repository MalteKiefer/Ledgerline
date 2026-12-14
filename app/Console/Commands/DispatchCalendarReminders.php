<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SendCalendarReminderPush;
use App\Models\AppNotification;
use App\Models\AppSettings;
use App\Models\CalendarReminder;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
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

    public function handle(): int
    {
        $now = Carbon::now();

        $due = CalendarReminder::query()
            ->whereNull('delivered_at')
            ->where('remind_at', '<=', $now)
            ->orderBy('remind_at')
            ->limit(500)
            ->get();

        $failed = 0;
        $pushEnabled = $due->isNotEmpty() && AppSettings::current()->ntfy_enabled;
        foreach ($due as $reminder) {
            try {
                // Commit the required in-app delivery and its acknowledgement
                // together. Overlapping workers must not create another bell.
                DB::transaction(function () use ($reminder, $now, $pushEnabled): void {
                    $pending = CalendarReminder::query()->whereKey($reminder->getKey())
                        ->whereNull('delivered_at')->lockForUpdate()->first();
                    if ($pending === null) {
                        return;
                    }
                    $note = AppNotification::create([
                        'user_id' => $pending->user_id, 'category' => 'calendar', 'level' => 'info',
                        'title' => 'Calendar reminder', 'body' => 'You have an upcoming event.',
                    ]);
                    if (! $note->exists || ! $pending->forceFill(['delivered_at' => $now, 'push_pending' => $pushEnabled])->save()) {
                        throw new \RuntimeException('Calendar delivery failed');
                    }
                });
            } catch (\Throwable $e) {
                $failed++;
                logger()->warning('Calendar delivery pending', ['error' => $e::class]);
            }
        }

        $enqueueFailed = 0;
        $pushQueue = config('queue.default') === 'sync' ? 'database' : null;
        $pending = CalendarReminder::query()->where('push_pending', true)
            ->where('delivered_at', '>=', $now->copy()->subDays(7))
            ->orderBy('delivered_at')->limit(500)->pluck('id');
        $lock = app(UniqueLock::class);
        foreach ($pending as $id) {
            if (! is_numeric($id)) {
                continue;
            }
            $job = (new SendCalendarReminderPush((int) $id))->onConnection($pushQueue);
            try {
                // Leave the durable pending marker until the worker sends or
                // exhausts retries. The unique lock avoids duplicate enqueues.
                if ($lock->acquire($job)) {
                    try {
                        Bus::dispatch($job);
                    } catch (\Throwable $e) {
                        $lock->release($job);
                        throw $e;
                    }
                }
            } catch (\Throwable $e) {
                $enqueueFailed++;
                logger()->warning('Calendar push waiting for queue', ['error' => $e::class]);
            }
        }

        // Prune delivered rows older than a week (append-only queue, not history).
        CalendarReminder::query()
            ->whereNotNull('delivered_at')
            ->where('delivered_at', '<', $now->copy()->subDays(7))
            ->delete();

        $this->info("Calendar reminders pending: {$failed}, push enqueue failures: {$enqueueFailed}.");

        return $failed > 0 || $enqueueFailed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
