<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Services\PracticeProvider;
use App\Domain\JournalPractice\Support\PracticeLesson;
use App\Domain\JournalPractice\Support\PracticeSchema;
use App\Domain\JournalPractice\Support\ReviewedAnswer;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

class PracticeReinforcementTest extends PracticeTestCase
{
    public function test_reviewed_alternative_gets_one_note_even_after_retry_and_reload(): void
    {
        $source = $this->source();
        $lesson = PracticeFixture::lesson();
        $lesson['exercise']['rubric']['alternatives'] = ['面白[おもしろ]かったです。'];
        $provider = $this->mock(PracticeProvider::class);
        $provider->shouldReceive('generate')->with('topics', \Mockery::any())->andReturn(PracticeFixture::topics());
        $provider->shouldReceive('generate')->with('lesson', \Mockery::any())->andReturn($lesson);
        $provider->shouldReceive('generate')->with('review', \Mockery::on(fn ($ctx) => $ctx['draft'] === PracticeLesson::validate($lesson)))
            ->atLeast()->once()->andReturn(['approved' => true, 'issues' => '']);
        $session = $this->prepare($source)->assertOk()->json('data');
        $opened = $this->turn($session, 'select', ['topicIds' => ['point-1']])->assertOk()
            ->assertJsonMissing(['reinforcement' => 'かった shows past tense.'])->json('data');
        $ready = $this->turn($opened, 'ready')->assertOk()->json('data');
        $request = ['requestId' => (string) Str::uuid(), 'text' => '面白かったです'];
        $result = $this->turn($ready, 'answer', $request)->assertOk()
            ->assertJsonPath('data.state.turns.2.kind', 'correct')
            ->assertJsonPath('data.state.turns.2.reinforcement', 'かった shows past tense.')
            ->assertJsonPath('data.state.turns.3.kind', 'question')->json('data.state.turns');
        $this->turn($ready, 'answer', $request)->assertOk()->assertJsonPath('data.state.turns', $result);
        $this->getJson('/api/journal/practice/'.$ready['id'])->assertOk()->assertJsonPath('data.state.turns', $result);
    }

    public function test_older_reviewed_exercise_without_a_note_still_acknowledges_the_answer(): void
    {
        $lesson = PracticeFixture::lesson();
        unset($lesson['exercise']['rubric']['reinforcement']);
        $state = ['lesson' => PracticeLesson::validate($lesson), 'turns' => []];
        $result = ReviewedAnswer::onMatch($state, ['requestId' => 'legacy', 'text' => 'おもしろかったです']);
        $this->assertSame('いいですね！', $result['turns'][1]['text']);
        $this->assertArrayNotHasKey('reinforcement', $result['turns'][1]);
    }

    public function test_both_generation_schemas_require_a_short_plain_note(): void
    {
        foreach (['lesson', 'exercise'] as $stage) {
            $rubric = PracticeSchema::forStage($stage)['properties']['exercise']['properties']['rubric'];
            $this->assertContains('reinforcement', $rubric['required']);
            $this->assertSame(PracticeSchema::REINFORCEMENT_PATTERN, $rubric['properties']['reinforcement']['pattern']);
        }
        $lesson = PracticeFixture::lesson();
        $lesson['exercise']['rubric']['reinforcement'] = str_repeat('に', 120);
        $this->assertEquals($lesson, PracticeLesson::validate($lesson));
    }

    public static function invalidNotes(): array
    {
        return [[''], ['  '], [null], [['text']], [str_repeat('に', 121)], ['行[い]きます'], ['<b>Nice!</b>'], ["に\n"]];
    }

    #[DataProvider('invalidNotes')]
    public function test_invalid_reinforcement_is_rejected(mixed $note): void
    {
        $lesson = PracticeFixture::lesson();
        $lesson['exercise']['rubric']['reinforcement'] = $note;
        $this->expectException(ValidationException::class);
        PracticeLesson::validate($lesson);
    }
}
