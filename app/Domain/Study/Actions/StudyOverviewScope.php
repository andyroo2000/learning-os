<?php

namespace App\Domain\Study\Actions;

use App\Domain\Study\Support\StudyListScopeFilter;

final readonly class StudyOverviewScope
{
    public ?string $courseId;

    public ?string $deckId;

    public function __construct(public int $userId, StudyCardFilters $filters)
    {
        $this->courseId = StudyListScopeFilter::normalizeId($filters->courseId, 'courseId', 'Study overview');
        $this->deckId = StudyListScopeFilter::normalizeId($filters->deckId, 'deckId', 'Study overview');
    }
}
