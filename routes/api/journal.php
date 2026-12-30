<?php

use App\Http\Controllers\Api\Journal\JournalAnalysisController;
use App\Http\Controllers\Api\Journal\JournalAudioController;
use App\Http\Controllers\Api\Journal\JournalClarificationController;
use App\Http\Controllers\Api\Journal\JournalConversationController;
use App\Http\Controllers\Api\Journal\JournalDocumentController;
use App\Http\Controllers\Api\Journal\JournalEntryController;
use App\Http\Controllers\Api\Journal\JournalQuestionController;
use App\Http\Controllers\Api\Journal\JournalReplyController;
use App\Http\Controllers\Api\Journal\JournalTimedAudioController;
use App\Http\Controllers\Api\Journal\JournalTutorController;
use App\Http\Controllers\Api\JournalPractice\PracticeController;
use App\Http\Middleware\JournalGenerationAvailable;
use Illuminate\Support\Facades\Route;

return static function (): void {
    Route::prefix('journal/practice')->middleware('throttle:120,1,journal-practice')->group(function (): void {
        Route::get('{practice}', [PracticeController::class, 'show'])->whereUlid('practice');
        Route::get('{practice}/events', [PracticeController::class, 'events'])->whereUlid('practice');
        Route::post('{practice}/turn', [PracticeController::class, 'respond'])->whereUlid('practice')->middleware('throttle:12,1,practice-turn')->middleware(JournalGenerationAvailable::class);
        Route::post('{practice}/retry', [PracticeController::class, 'retry'])->whereUlid('practice')->middleware('throttle:6,1,practice-retry')->middleware(JournalGenerationAvailable::class);
    });
    Route::post('journal/entries/{entry}/practice', [PracticeController::class, 'prepare'])->whereUlid('entry')->middleware('throttle:6,1,practice-prepare')->middleware(JournalGenerationAvailable::class);
    Route::get('journal/tutor', [JournalTutorController::class, 'show'])->middleware('throttle:120,1,journal');
    Route::put('journal/tutor', [JournalTutorController::class, 'save'])->middleware('throttle:30,1,journal-tutor');
    Route::get('journal/voices', [JournalAudioController::class, 'voices'])->middleware('throttle:120,1,journal');
    Route::prefix('journal/entries')->middleware('throttle:120,1,journal')->group(function (): void {
        Route::get('/', [JournalEntryController::class, 'index']);
        Route::get('{entry}', [JournalEntryController::class, 'show'])->whereUlid('entry');
        Route::put('{entryId}', [JournalEntryController::class, 'save'])->whereUlid('entryId');
        Route::get('{entry}/deletion-preview', [JournalEntryController::class, 'deletionPreview'])->whereUlid('entry');
        Route::delete('{entryId}', [JournalEntryController::class, 'destroy'])->whereUlid('entryId');
        Route::post('{entryId}/clarification', [JournalClarificationController::class, 'start'])->whereUlid('entryId')->middleware('throttle:10,1,journal-clarify')->middleware(JournalGenerationAvailable::class);
        Route::get('{entry}/clarification', [JournalClarificationController::class, 'show'])->whereUlid('entry');
        Route::post('{entryId}/clarification/{clarificationId}/answer', [JournalClarificationController::class, 'answer'])->whereUlid('entryId')->whereUlid('clarificationId')->middleware('throttle:20,1,journal-clarify-answer')->middleware(JournalGenerationAvailable::class);
        Route::post('{entryId}/submit', [JournalAnalysisController::class, 'submit'])->whereUlid('entryId')->middleware('throttle:3,1,journal-submit')->middleware(JournalGenerationAvailable::class);
        Route::post('{entry}/question', [JournalQuestionController::class, 'prepare'])->whereUlid('entry')->middleware('throttle:30,1,journal-question')->middleware(JournalGenerationAvailable::class);
        Route::post('{entry}/questions/{questionId}/retry', [JournalQuestionController::class, 'retry'])->whereUlid('entry')->whereUlid('questionId')->middleware('throttle:5,1,journal-question-retry')->middleware(JournalGenerationAvailable::class);
        Route::get('{entry}/questions/{questionId}/audio', [JournalQuestionController::class, 'audio'])->whereUlid('entry')->whereUlid('questionId');
        Route::get('{entry}/questions/{questionId}', [JournalQuestionController::class, 'show'])->whereUlid('entry')->whereUlid('questionId');
        Route::post('{entry}/audio/timed', [JournalTimedAudioController::class, 'entry'])->whereUlid('entry')->middleware(JournalGenerationAvailable::class);
        Route::post('{entry}/questions/{questionId}/audio/timed', [JournalTimedAudioController::class, 'question'])->whereUlid('entry')->whereUlid('questionId')->middleware(JournalGenerationAvailable::class);
        Route::post('{entry}/audio', [JournalAudioController::class, 'audio'])->whereUlid('entry')->middleware(JournalGenerationAvailable::class);
        Route::get('{entry}/audio', [JournalAudioController::class, 'state'])->whereUlid('entry');
        Route::put('{entry}/replies/{replyId}', [JournalReplyController::class, 'save'])->whereUlid('entry')->whereUlid('replyId')->middleware('throttle:3,1,journal-reply')->middleware(JournalGenerationAvailable::class);
        Route::get('{entry}/replies/{replyId}', [JournalReplyController::class, 'show'])->whereUlid('entry')->whereUlid('replyId');
        Route::put('{entry}/corrected', [JournalDocumentController::class, 'edit'])->whereUlid('entry')->middleware('throttle:5,1,journal-edit');
        Route::put('{entry}/suggestion', [JournalDocumentController::class, 'suggestion'])->whereUlid('entry');
        Route::post('{entry}/undo', [JournalReplyController::class, 'undo'])->whereUlid('entry');
        Route::get('{entry}/conversation', [JournalConversationController::class, 'show'])->whereUlid('entry');
        Route::post('{entryId}/conversation', [JournalConversationController::class, 'create'])->whereUlid('entryId')->middleware('throttle:10,1,journal-conversation');
        Route::get('{entry}/analysis', [JournalAnalysisController::class, 'show'])->whereUlid('entry');
    });
};
