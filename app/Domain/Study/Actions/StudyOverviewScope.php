<?php

namespace App\Domain\Study\Actions;

use App\Domain\Study\Support\StudyListScopeFilter;

final readonly class StudyOverviewScope
{
    public ?string $courseId;

    public ?string $deckId;

    public function __construct(public int $userId, ?string $courseId, ?string $deckId)
    {
        $this->courseId = StudyListScopeFilter::normalizeId($courseId, 'courseId', 'Study overview');
        $this->deckId = StudyListScopeFilter::normalizeId($deckId, 'deckId', 'Study overview');
    }
}
