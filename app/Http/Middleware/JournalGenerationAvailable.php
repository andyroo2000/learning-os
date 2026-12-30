<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class JournalGenerationAvailable
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('journal.generation_paused')) {
            return response()->json([
                'message' => 'Feedback, practice and audio are paused. Keep writing and try again later.',
            ], 503, ['Cache-Control' => 'private, no-store', 'Retry-After' => '300']);
        }

        return $next($request);
    }
}
