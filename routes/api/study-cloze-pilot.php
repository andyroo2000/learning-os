<?php

use App\Domain\Reviews\Support\CardReviewEventCreateRateLimiter;
use App\Domain\Study\Support\ClozeContextGenerationRateLimiter;
use App\Domain\Study\Support\StudyCompatibilityTrafficRateLimiter;
use App\Http\Controllers\Api\Study\ClozeActivityController;
use App\Http\Controllers\Api\Study\ClozeContextController;
use App\Http\Controllers\Api\Study\ClozeContextGenerationController;
use App\Http\Controllers\Api\Study\ClozeConversionController;
use App\Http\Controllers\Api\Study\ClozeIntroductionController;
use App\Http\Controllers\Api\Study\ClozeOfflineController;
use App\Http\Controllers\Api\Study\ClozePilotController;
use App\Http\Controllers\Api\Study\ClozePlaybackController;
use App\Http\Controllers\Api\Study\ClozePolicyController;
use App\Http\Controllers\Api\Study\ClozeReportController;
use Illuminate\Support\Facades\Route;

return static function (): void {
    Route::post('/study/cloze-pilot/{targetId}/attempts/{attemptId}/reports/{activityId}', [ClozeReportController::class, 'store'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::post('/study/cloze-pilot/{targetId}/attempts/{attemptId}/audio/{activityId}', [ClozePlaybackController::class, 'store'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::post('/study/cloze-pilot/{targetId}/offline/{leaseId}/introductions/{reservationId}', [ClozeIntroductionController::class, 'store'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::post('/study/cloze-pilot/{targetId}/offline/{leaseId}/events', [ClozeOfflineController::class, 'sync'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::post('/study/cloze-pilot/{targetId}/offline/{leaseId}', [ClozeOfflineController::class, 'prepare'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::post('/study/cloze-pilot/{targetId}/activities/{activityId}', [ClozeActivityController::class, 'store'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::put('/study/cloze-conversions/{planId}', [ClozeConversionController::class, 'preview'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::post('/study/cloze-conversions/{planId}/apply', [ClozeConversionController::class, 'apply'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::post('/study/cloze-pilot/{targetId}/contexts/{contextId}/generations', [ClozeContextGenerationController::class, 'store'])
        ->middleware('throttle:'.ClozeContextGenerationRateLimiter::NAME);
    Route::get('/study/cloze-pilot/{targetId}/contexts/{contextId}/generations/{generationId}', [ClozeContextGenerationController::class, 'show'])
        ->middleware('throttle:'.StudyCompatibilityTrafficRateLimiter::READ_NAME);
    Route::put('/study/cloze-pilot/{targetId}/policy', [ClozePolicyController::class, 'update'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::get('/study/cloze-pilot/{targetId}/contexts', [ClozeContextController::class, 'index'])
        ->middleware('throttle:'.StudyCompatibilityTrafficRateLimiter::READ_NAME);
    Route::put('/study/cloze-pilot/{targetId}/contexts/{contextId}', [ClozeContextController::class, 'update'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::get('/study/cloze-pilot', [ClozePilotController::class, 'index'])
        ->middleware('throttle:'.StudyCompatibilityTrafficRateLimiter::READ_NAME);
    Route::post('/study/cloze-pilot/{targetId}/begin', [ClozePilotController::class, 'begin'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
    Route::post('/study/cloze-pilot/{targetId}/attempts/{attemptId}', [ClozePilotController::class, 'update'])
        ->middleware('throttle:'.CardReviewEventCreateRateLimiter::NAME);
};
