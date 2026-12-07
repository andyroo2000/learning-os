<?php

namespace App\Domain\Study\ClozeIntroduction;

use App\Domain\Flashcards\Enums\CardSourceKind;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozeQueue\ClozeLessonScope;
use App\Domain\Study\Models\CardIntroductionCohort;
use App\Domain\Study\Models\StudySettings;
use App\Domain\Study\Support\StudyPileAccess;
use App\Domain\Study\Support\StudyPileQueue;
use Illuminate\Support\Carbon;

final class ClozeLessonAuthorization
{
    // Availability/source activity is checked before this selection-scope predicate.
    // Single-card mutations only: shared queue reads use their batched scope snapshot.
    public static function allows(Card $card, int $userId, array $scope, Carbon $now): bool
    {
        self::assertOwned($userId, $scope);
        $settings = $scope === [] ? StudySettings::query()->where('user_id', $userId)->first() : null;

        return ClozeLessonScope::allows($card, $scope, $settings, $now);
    }

    private static function assertOwned(int $userId, array $scope): void
    {
        if (isset($scope['cohortId'])) {
            CardIntroductionCohort::query()->where('user_id', $userId)->whereKey($scope['cohortId'])
                ->where('source_kind', CardSourceKind::LessonFollowup->value)->firstOrFail();
        }
        if (isset($scope['pileId']) && ! in_array($scope['pileId'], [StudyPileQueue::UNCATEGORIZED, StudyPileQueue::LEARN_SOON], true)) {
            StudyPileAccess::owned($userId, $scope['pileId']);
        }
    }
}
