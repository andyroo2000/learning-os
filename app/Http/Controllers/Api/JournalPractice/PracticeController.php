<?php

namespace App\Http\Controllers\Api\JournalPractice;

use App\Domain\Journal\Models\JournalEntry;
use App\Domain\JournalPractice\Actions\PracticeDispatch;
use App\Domain\JournalPractice\Actions\PreparePractice;
use App\Domain\JournalPractice\Actions\RespondToPractice;
use App\Domain\JournalPractice\Models\PracticeSession;
use App\Domain\JournalPractice\Support\PracticeEvents;
use App\Http\Controllers\Controller;
use App\Http\Requests\JournalPractice\PracticePrepareRequest;
use App\Http\Requests\JournalPractice\PracticeTurnRequest;
use App\Http\Resources\JournalPractice\PracticeSessionResource;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PracticeController extends Controller
{
    public function prepare(PracticePrepareRequest $request, JournalEntry $entry, PreparePractice $prepare): PracticeSessionResource
    {
        abort_unless($entry->user_id === $request->user()->id, 404);

        return new PracticeSessionResource($prepare->handle($entry, $request->validated('analysisId')));
    }

    public function show(Request $request, PracticeSession $practice): PracticeSessionResource
    {
        $this->authorizeSession($request, $practice);
        PracticeDispatch::expire($practice->pending_id);

        return new PracticeSessionResource($practice);
    }

    public function events(Request $request, PracticeSession $practice): StreamedResponse
    {
        $this->authorizeSession($request, $practice);
        $input = $request->validate(['version' => ['required', 'integer', 'min:1', 'max:2147483647']]);

        return response()->stream(static function () use ($practice, $input): void {
            $event = PracticeEvents::wait($practice, (int) $input['version']);
            echo "retry: 4000\ndata: {$event}\n\n";
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-store, no-transform', 'X-Accel-Buffering' => 'no']);
    }

    public function respond(PracticeTurnRequest $request, PracticeSession $practice, RespondToPractice $respond): PracticeSessionResource
    {
        $this->authorizeSession($request, $practice);

        return new PracticeSessionResource($respond->handle($practice, $request->validated()));
    }

    public function retry(Request $request, PracticeSession $practice, RespondToPractice $respond): PracticeSessionResource
    {
        $this->authorizeSession($request, $practice);

        return new PracticeSessionResource($respond->retryPending($practice));
    }

    private function authorizeSession(Request $request, PracticeSession $session): void
    {
        abort_unless($session->user_id === $request->user()->id && $session->entry !== null, 404);
    }
}
