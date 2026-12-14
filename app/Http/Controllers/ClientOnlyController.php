<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/** Older clients must never receive a successful response for a plaintext operation. */
final class ClientOnlyController
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['error' => 'client_processing_required'], 410)
            ->header('Cache-Control', 'no-store');
    }
}
