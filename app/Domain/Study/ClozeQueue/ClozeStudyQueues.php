<?php

namespace App\Domain\Study\ClozeQueue;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Actions\BuildStudyOfflineReserveAction;
use App\Domain\Study\Actions\GetStudyOverviewAction;
use App\Domain\Study\Models\StudySettings;
use App\Domain\Study\Results\StartStudySessionResult;
use App\Domain\Study\Services\SelectNewStudyCards;
use App\Domain\Study\Support\StudyPileQueue;
use Illuminate\Database\Eloquent\Builder;

final class ClozeStudyQueues
{
    public function __construct(private readonly GetStudyOverviewAction $overview, private readonly SelectNewStudyCards $newCards) {}

    public function overview(int $userId, array $scope): array
    {
        return $this->overviewFor($userId, $scope, ClozeQueueSnapshot::load($userId, $scope));
    }

    public function session(int $userId, array $scope, bool $lessons = false): StartStudySessionResult
    {
        $now = $scope['now'] ?? now();
        $snapshot = ClozeQueueSnapshot::load($userId, $scope);
        $overview = $this->overviewFor($userId, $scope, $snapshot);
        $statuses = $lessons ? ['new'] : ['learning', 'review', 'relearning'];
        $settings = $lessons ? StudySettings::query()->where('user_id', $userId)->first() : null;
        $accept = $lessons ? fn (Card $card) => ClozeNewCardEligibility::allows($card, $settings, $now) : null;
        $query = $this->query($userId, $scope, $snapshot->ready($now, $statuses, $accept)->modelKeys());
        if (! $lessons) {
            $cards = $query->whereIn('cards.study_status', ['learning', 'review', 'relearning'])
                ->where('cards.due_at', '<=', $now)->orderBy('cards.due_at')->orderBy('cards.id')->get();
        } else {
            $query->where('cards.study_status', 'new');
            $cards = isset($scope['pileId'])
                ? StudyPileQueue::select($query, ['pile_id' => $scope['pileId'], 'user_id' => $userId, 'now' => $now, 'limit' => $overview['lesson_batch_size']])
                : $this->newCards->handle($query, $userId, $overview['lesson_batch_size'], $now, $scope['timeZone'] ?? null);
        }

        return new StartStudySessionResult($overview, $cards);
    }

    public function reserve(int $userId, array $scope): array
    {
        $now = $scope['now'] ?? now();
        $horizon = $now->copy()->addDays(BuildStudyOfflineReserveAction::RESERVE_DAYS);
        $snapshot = ClozeQueueSnapshot::load($userId, $scope);
        $query = $this->query($userId, $scope, $snapshot->eligible($horizon)->modelKeys());
        $scheduled = (clone $query)->whereIn('cards.study_status', ['learning', 'review', 'relearning'])
            ->where('cards.due_at', '<=', $horizon)->orderBy('cards.due_at')->orderBy('cards.id')
            ->limit(BuildStudyOfflineReserveAction::MAX_SCHEDULED_CARDS)->get();
        $daily = StudySettings::query()->where('user_id', $userId)->value('new_cards_per_day') ?? StudySettings::DEFAULT_NEW_CARDS_PER_DAY;
        $new = $this->newCards->handle($query->where('cards.study_status', 'new'), $userId,
            $daily * BuildStudyOfflineReserveAction::RESERVE_DAYS, $now, $scope['timeZone'] ?? null, $horizon);

        return ['cards' => $scheduled->concat($new), 'generated_at' => $now, 'horizon_ends_at' => $horizon];
    }

    private function overviewFor(int $userId, array $scope, ClozeQueueSnapshot $snapshot): array
    {
        $now = $scope['now'] ?? now();
        $overview = $this->overview->handle(userId: $userId, timeZone: $scope['timeZone'] ?? null, now: $now,
            deckId: $scope['deckId'] ?? null, courseId: $scope['courseId'] ?? null);

        return ClozeQueueOverview::merge($overview, $snapshot, compact('userId', 'now'));
    }

    private function query(int $userId, array $scope, array $ids): Builder
    {
        return Card::query()->ownedByActiveDeck($userId)->whereProgressionAvailable($ids)
            ->when($scope['deckId'] ?? null, fn ($query, $id) => $query->where('cards.deck_id', $id))
            ->when($scope['courseId'] ?? null, fn ($query, $id) => $query->where('decks.course_id', $id));
    }
}
