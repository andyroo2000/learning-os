<?php

namespace App\Domain\Study\Actions;

final readonly class StudyCardFilters
{
    public function __construct(public ?string $deckId = null, public ?string $courseId = null) {}
}
