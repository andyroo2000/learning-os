<?php

namespace Tests\Unit\Domain\Study;

use App\Domain\Study\Results\DailyAudioAmbienceBoundary as Boundary;
use App\Domain\Study\Support\DailyAudioAmbienceTimeline;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DailyAudioAmbienceTimelineTest extends TestCase
{
    public function test_recognition_resumes_the_same_question_after_clean_english(): void
    {
        $timeline = new DailyAudioAmbienceTimeline;
        $timeline->boundary(Boundary::start(), 1);
        $timeline->boundary(Boundary::end(), 20);
        $timeline->boundary(Boundary::resume(), 26);
        $timeline->boundary(Boundary::end(), 40);
        $timeline->boundary(Boundary::start(), 45);
        $timeline->boundary(Boundary::end(), 60);
        $this->assertSame([
            [['start' => 1.0, 'end' => 20.0], ['start' => 26.0, 'end' => 40.0]],
            [['start' => 45.0, 'end' => 60.0]],
        ], $timeline->questions());
    }

    #[DataProvider('invalidBoundaries')]
    public function test_invalid_boundaries_fail_instead_of_covering_english(array $operations): void
    {
        $timeline = new DailyAudioAmbienceTimeline;
        $this->expectException(LogicException::class);
        foreach ($operations as $index => $operation) {
            $timeline->boundary(Boundary::$operation(), $index * 10);
        }
        $timeline->questions();
    }

    public static function invalidBoundaries(): array
    {
        return ['resume' => [['resume']], 'end' => [['end']], 'nested' => [['start', 'start']], 'unfinished' => [['start']]];
    }
}
