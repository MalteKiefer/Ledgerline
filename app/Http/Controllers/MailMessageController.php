<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\MailMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;

/** Owner scoped listing of sealed messages and their delivery metadata. */
class MailMessageController extends Controller
{
    private const MAX_PER_PAGE = 1000;

    /**
     * Paginated, owner-scoped ledger listing.
     *
     * Query params:
     *   ?account_id= – restrict to one of the caller's own accounts
     *   ?folder=     – exact folder match (e.g. "INBOX")
     *   ?page=       – page number (default 1)
     *   ?per_page=   – rows per page, clamped 1..1000 (default 50)
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);
        $perPage = min(max(1, $request->integer('per_page', 50)), self::MAX_PER_PAGE);

        $wantTrashed = $request->boolean('trashed');
        $query = MailMessage::query()
            ->ownedBy($user->id)
            // Trashed = hidden (soft archive). Excluded by default; ?trashed=1
            // returns ONLY the trashed ones. Nothing is ever hard-deleted.
            ->when($wantTrashed, fn ($q) => $q->whereNotNull('trashed_at'), fn ($q) => $q->whereNull('trashed_at'))
            ->when($request->filled('account_id'), fn ($q) => $q->where('account_id', $request->integer('account_id')))
            ->when($request->filled('folder'), fn ($q) => $q->where('folder', $request->string('folder')->value()))
            ->orderByDesc('created_at')->orderByDesc('id');

        // The browser can walk deep encrypted archives without loading every
        // earlier ledger row or counting the archive on each request. Preserve
        // numbered pagination for callers that use the existing API contract.
        if ($request->boolean('cursor_paging')) {
            $request->validate(['cursor' => ['nullable', 'string', 'max:512']]);
            $encoded = $request->input('cursor');
            $cursor = is_string($encoded) ? Cursor::fromEncoded($encoded) : null;
            if ($request->filled('cursor')) {
                abort_unless($cursor !== null, 422, 'Invalid mail cursor.');
                try {
                    $date = $cursor->parameter('ledger_order');
                    $id = $cursor->parameter('id');
                    abort_unless(is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $date)
                        && is_string($id) && Str::isUuid($id), 422, 'Invalid mail cursor.');
                    $parsed = date_parse($date);
                    abort_if($parsed['error_count'] || $parsed['warning_count'], 422, 'Invalid mail cursor.');
                } catch (\UnexpectedValueException) {
                    abort(422, 'Invalid mail cursor.');
                }
            }

            // Old archive rows can lack timestamps. A stable non-null value
            // keeps those rows traversable after all normally dated messages.
            $paginator = $query->reorder()
                ->select('mail_messages.*')
                ->selectRaw("COALESCE(created_at, '1970-01-01 00:00:00') as ledger_order")
                ->orderByDesc('ledger_order')->orderByDesc('id')
                ->cursorPaginate($perPage, cursor: $cursor);

            return response()->json([
                'data' => $paginator->getCollection()->map(fn (MailMessage $m): array => $this->present($m))->all(),
                'meta' => [
                    'next_cursor' => $paginator->nextCursor()?->encode(),
                ],
            ]);
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (MailMessage $m): array => $this->present($m))->all(),
            'meta' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function present(MailMessage $message): array
    {
        return [
            'id' => $message->id,
            'account_id' => $message->account_id,
            'folder' => $message->folder,
            'size' => $message->size,
            'created_at' => $message->created_at?->toIso8601String(),
            'sealed_key' => $message->sealed_key,
            'trashed' => $message->trashed_at !== null,
            // Per-message sealed envelope (headers) for the fast list/search index;
            // null until the client has built it (see MailEnvelopeController).
            'envelope' => $message->envelope,
            'envelope_key' => $message->envelope_key,
        ];
    }
}
