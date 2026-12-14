<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CalendarReminder;
use App\Models\ModuleStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Opaque reminder registration for the zero-knowledge calendar. The client expands
 * recurrences locally and PUTs the FULL upcoming set of fire timestamps (never the
 * event title/content). This replaces the caller's future, undelivered reminders —
 * delivered rows (history) are left untouched. The scheduler pushes a generic
 * notification at each time. Metadata trade-off documented in the security register.
 *
 * Guard-agnostic (`$request->user()` via requireUser): mounted on both the web
 * (session) and /api/v1 (Sanctum abilities:device) routes.
 */
class CalendarReminderController extends Controller
{
    private const MAX = 2000;

    public function update(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);
        $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'reminders' => ['present', 'array', 'list', 'max:'.self::MAX],
            'reminders.*' => ['array:remind_at'],
            'reminders.*.remind_at' => ['required', 'date_format:Y-m-d\TH:i:00.000\Z', 'distinct'],
        ]);

        $now = Carbon::now();
        /** @var array<int, array<string, mixed>> $incoming */
        $incoming = (array) $request->input('reminders');

        $version = $request->integer('version');
        DB::transaction(function () use ($user, $incoming, $now, $version): void {
            // A stale tab must not restore a schedule after the owner opted out.
            $calendar = ModuleStore::query()->where('user_id', $user->id)
                ->where('module', 'calendar')->lockForUpdate()->first();
            abort_if(! $calendar || (int) $calendar->version !== $version, 409);

            // Only future, undelivered rows are the client's to replace.
            CalendarReminder::query()
                ->where('user_id', $user->id)
                ->whereNull('delivered_at')
                ->where('remind_at', '>', $now)
                ->delete();

            $rows = [];
            foreach ($incoming as $r) {
                if (! is_array($r)) {
                    continue;
                }
                $ra = $r['remind_at'] ?? null;
                if (! is_string($ra)) {
                    continue;
                }
                try {
                    $at = Carbon::parse($ra);
                } catch (\Throwable) {
                    continue;
                }
                if ($at->lessThanOrEqualTo($now)) {
                    continue; // never register a fire time in the past
                }
                $rows[] = [
                    'user_id' => $user->id,
                    'event_id' => (string) Str::uuid(),
                    'recurrence_id' => null,
                    'remind_at' => $at,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                CalendarReminder::query()->insert($chunk);
            }
        });

        $count = CalendarReminder::query()
            ->where('user_id', $user->id)
            ->whereNull('delivered_at')
            ->where('remind_at', '>', $now)
            ->count();

        return response()->json(['count' => $count]);
    }
}
