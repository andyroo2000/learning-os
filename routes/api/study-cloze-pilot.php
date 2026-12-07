<?php

use App\Domain\Reviews\Support\CardReviewEventCreateRateLimiter;
use App\Domain\Study\Support\StudyCompatibilityTrafficRateLimiter;
use App\Http\Controllers\Api\Study\ClozePilotController;
use Illuminate\Support\Facades\Route;

return static function (): void {
    Route::get('/study/cloze-pilot', [ClozePilotController::class, 'index'])
        ->middleware('throttle:'.StudyCompatibilityTrafficRateLimiter::READ_NAME);
    Route::post('/study/cloze-pilot/{targetId}/begin', [ClozePilotController::class, 'begin'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::post('/study/cloze-pilot/{targetId}/attempts/{attemptId}', [ClozePilotController::class, 'update'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
};
