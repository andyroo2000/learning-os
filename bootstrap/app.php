<?php

use App\Domain\Admin\Exceptions\AdminMutationException;
use App\Domain\Auth\Exceptions\InvalidCurrentPasswordException;
use App\Domain\Flashcards\Exceptions\LearningPathConflictException;
use App\Domain\Japanese\Exceptions\WaniKaniApiException;
use App\Domain\Japanese\Exceptions\WaniKaniSyncInProgressException;
use App\Domain\Journal\Exceptions\JournalVersionConflict;
use App\Domain\Sync\Exceptions\StaleSyncFeedCheckpointException;
use App\Http\Middleware\JournalGenerationAvailable;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        // Respond consistently before route bindings can reveal whether an entry exists.
        $middleware->prependToPriorityList(
            SubstituteBindings::class,
            JournalGenerationAvailable::class,
        );
        // Preserve learner writing exactly for anchored feedback.
        $journalRequest = static fn (Request $request): bool => $request->is('api/journal/*', 'api/learn/*');
        $middleware->trimStrings(except: [$journalRequest]);
        $middleware->convertEmptyStringsToNull(except: [$journalRequest]);
        // Browser analytics is anonymous telemetry and sendBeacon cannot attach an XSRF header.
        $middleware->validateCsrfTokens(except: ['api/convolab/browser/tools/analytics']);
        $middleware->redirectGuestsTo(static fn (): null => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            static fn (Request $request, Throwable $exception): bool => $request->is('api/*')
                || $request->expectsJson(),
        );
        $exceptions->dontReport(AdminMutationException::class);
        $exceptions->dontReport(JournalVersionConflict::class);
        $exceptions->render(function (JournalVersionConflict $exception): JsonResponse {
            return response()->json(['message' => $exception->getMessage(), 'reason' => 'journal_version_conflict'], 409);
        });
        $exceptions->dontReport(InvalidCurrentPasswordException::class);
        $exceptions->dontReport(LearningPathConflictException::class);
        $exceptions->dontReport(StaleSyncFeedCheckpointException::class);
        $exceptions->dontReport([WaniKaniApiException::class, WaniKaniSyncInProgressException::class]);

        $exceptions->render(function (WaniKaniApiException $exception, Request $request): ?JsonResponse {
            if (! $request->expectsJson()) {
                return null;
            }

            return response()->json(['message' => $exception->getMessage()], $exception->getCode());
        });

        $exceptions->render(function (AdminMutationException $exception, Request $request): ?JsonResponse {
            if (! $request->expectsJson()) {
                return null;
            }

            return response()->json(['message' => $exception->getMessage()], $exception->status());
        });

        $exceptions->render(function (InvalidCurrentPasswordException $exception, Request $request): ?JsonResponse {
            if (! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'message' => $exception->getMessage(),
                'errors' => [
                    'current_password' => [$exception->getMessage()],
                ],
            ], 422);
        });

        $exceptions->render(function (LearningPathConflictException $exception, Request $request): ?JsonResponse {
            if (! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'message' => $exception->getMessage(),
                'reason' => $exception->reason(),
            ], 409);
        });

        $exceptions->render(function (WaniKaniSyncInProgressException $exception, Request $request): ?JsonResponse {
            if (! $request->expectsJson()) {
                return null;
            }

            return response()->json(['message' => $exception->getMessage()], 409);
        });

        $exceptions->render(function (StaleSyncFeedCheckpointException $exception, Request $request): ?JsonResponse {
            if (! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'message' => $exception->getMessage(),
                'reason' => $exception->reason(),
                'meta' => [
                    'after_checkpoint' => $exception->afterCheckpoint(),
                    'oldest_available_checkpoint' => $exception->oldestAvailableCheckpoint(),
                    'domain' => $exception->domain(),
                    'resource_type' => $exception->resourceType(),
                    'resource_id' => $exception->resourceId(),
                    'operation' => $exception->operation(),
                    'required_action' => $exception->requiredAction(),
                ],
            ], 409);
        });
    })->create();
