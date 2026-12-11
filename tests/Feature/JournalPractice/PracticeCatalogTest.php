<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\Journal\Models\JournalAnalysis;
use App\Domain\JournalPractice\Actions\CatalogFirstLesson;
use App\Domain\JournalPractice\Actions\ProcessPractice;
use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Models\PracticeSession;
use App\Domain\JournalPractice\Services\PracticeProvider;
use App\Domain\JournalPractice\Support\PracticeLesson;
use App\Domain\JournalPractice\Support\StarterObjective;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

class PracticeCatalogTest extends PracticeTestCase
{
    private function topicsProvider(): mixed
    {
        $provider = $this->mock(PracticeProvider::class);
        $topics = PracticeFixture::topics();
        $topics['topics'][0]['starterObjective'] = StarterObjective::Adjective->value;
        $provider->shouldReceive('generate')->with('topics', \Mockery::any())->andReturn($topics);

        return $provider;
    }

    private function select(string $extraText = ''): PracticeOperation
    {
        $analysis = $this->source();
        if ($extraText !== '') {
            $analysis = $analysis->replicate();
            $analysis->source_version++;
            $segments = $analysis->result['segments'];
            $segments[] = ['kind' => 'plain', 'text' => $extraText, 'reading' => $extraText];
            $analysis->forceFill(['source_body' => $analysis->source_body.$extraText, 'result' => ['segments' => $segments]])->save();
        }
        $prepared = $this->prepare($analysis)->assertOk()->assertJsonMissingPath('data.state.topics.0.starterObjective')->json('data');
        Queue::fake();
        $this->turn($prepared, 'select', ['topicIds' => ['point-1']])->assertOk()->assertJsonPath('data.busy', true);

        return PracticeOperation::findOrFail(PracticeSession::findOrFail($prepared['id'])->pending_id);
    }

    private function work(PracticeOperation $operation): void
    {
        $operation->refresh();
        app(ProcessPractice::class)->handle($operation->id, $operation->stage, $operation->repairs, $operation->attempt);
    }

    public function test_first_selection_still_requires_a_separate_review_before_publication(): void
    {
        $provider = $this->topicsProvider();
        $provider->shouldNotReceive('generate')->with('lesson', \Mockery::any());
        $op = $this->select();
        $lesson = CatalogFirstLesson::forOperation($op);
        $provider->shouldReceive('generate')->with('review', \Mockery::on(fn ($ctx) => $ctx['draft'] === $lesson && $ctx['catalogReview'] === true
            && $ctx['topic']['id'] === 'point-1' && $ctx['source']['body'] === $op->session->source['body']))->once()
            ->andReturn(['approved' => true, 'issues' => '']);
        $this->work($op);
        $this->getJson('/api/journal/practice/'.$op->session_id)->assertOk()->assertJsonPath('data.state.lesson', null)->assertJsonPath('data.busy', true);
        $this->work($op);
        $this->getJson('/api/journal/practice/'.$op->session_id)->assertOk()->assertJsonPath('data.state.lesson.teaching', $lesson['teaching'])
            ->assertJsonMissingPath('data.state.lesson.exercise.rubric')->assertJsonPath('data.busy', false);
    }

    public function test_rejected_catalog_draft_preserves_one_normal_tutor_repair_and_cannot_loop(): void
    {
        $provider = $this->topicsProvider();
        $rejection = ['approved' => false, 'issues' => 'Test another scenario.'];
        $provider->shouldReceive('generate')->with('review', \Mockery::on(fn ($ctx) => $ctx['catalogReview'] ?? false))->once()->andReturn($rejection);
        $provider->shouldReceive('generate')->with('review', \Mockery::on(fn ($ctx) => ! isset($ctx['catalogReview'])))->twice()->andReturn($rejection);
        $provider->shouldReceive('generate')->with('lesson', \Mockery::any())->twice()->andReturn(PracticeFixture::lesson());
        $op = $this->select();
        $this->work($op);
        $this->work($op);
        $this->assertSame([2, 0], [$op->refresh()->attempt, $op->repairs]);
        app(ProcessPractice::class)->handle($op->id, 'lesson', 0, 1);
        $this->assertSame('queued', $op->fresh()->status);
        for ($i = 0; $i < 4; $i++) {
            $this->work($op);
        }
        $this->assertSame([2, 1, 'failed'], [$op->refresh()->attempt, $op->repairs, $op->status]);
        $this->assertNull($op->session->state['lesson']);
    }

    public function test_identical_answer_in_kana_and_disabled_catalog_each_use_the_regular_author(): void
    {
        $this->topicsProvider();
        $op = $this->select('すーぷは あつかったです！');
        $this->assertNull(CatalogFirstLesson::forOperation($op));
        $op->session->forceFill(['source' => PracticeFixture::source()])->save();
        $this->assertNotNull(CatalogFirstLesson::forOperation($op));
        config(['journal.practice_starter_catalog' => false]);
        $this->assertNull(CatalogFirstLesson::forOperation($op));
    }

    public function test_repeat_selections_and_background_operations_do_not_get_the_catalog(): void
    {
        $this->topicsProvider();
        $op = $this->select();
        $prior = $op->replicate()->forceFill(['id' => (string) Str::uuid(), 'status' => 'done']);
        $prior->save();
        $this->assertNull(CatalogFirstLesson::forOperation($op));
        $prior->delete();
        foreach (['another', 'starter', 'next'] as $action) {
            $op->input = ['action' => $action];
            $this->assertNull(CatalogFirstLesson::forOperation($op));
        }
    }

    public function test_all_catalog_assets_pass_the_existing_lesson_validator(): void
    {
        foreach (StarterObjective::cases() as $objective) {
            $lesson = File::json(resource_path('journal-practice/starters/'.$objective->value.'.json'));
            $this->assertNotEmpty($lesson['exercise']['rubric']['reinforcement']);
            $this->assertEquals($lesson, PracticeLesson::validate($lesson));
        }
    }

    public function test_only_catalog_review_appends_the_source_transfer_instruction(): void
    {
        config(['services.openai.api_key' => 'test', 'services.openai.base_url' => 'https://example.test']);
        Http::fake(['*' => Http::response(['status' => 'completed', 'output' => [
            ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"approved":true,"issues":""}']]],
        ]])]);
        $provider = app(PracticeProvider::class);
        $provider->generate('review', ['draft' => PracticeFixture::lesson()]);
        $provider->generate('review', ['draft' => PracticeFixture::lesson(), 'catalogReview' => true]);
        $prompts = Http::recorded()->map(fn ($pair) => $pair[0]['input'][0]['content'])->all();
        $directory = resource_path('prompts/journal-practice/');
        $ordinary = File::get($directory.'common.txt')."\n\n".File::get($directory.'review.txt');
        $this->assertSame([$ordinary, $ordinary."\n\n".File::get($directory.'catalog-review.txt')], $prompts);
    }

    public function test_practice_on_another_analysis_only_disqualifies_the_same_account(): void
    {
        $this->topicsProvider();
        $op = $this->select();
        $this->saveSelectionOn($this->source(), $op);
        $this->assertNotNull(CatalogFirstLesson::forOperation($op));
        $sameAccount = JournalAnalysis::findOrFail($op->session->analysis_id)->replicate();
        $sameAccount->source_version++;
        $sameAccount->save();
        $this->saveSelectionOn($sameAccount, $op);
        $this->assertNull(CatalogFirstLesson::forOperation($op));
    }

    private function saveSelectionOn(JournalAnalysis $analysis, PracticeOperation $op): void
    {
        $session = $op->session->replicate()->forceFill(['user_id' => $analysis->entry->user_id, 'entry_id' => $analysis->entry_id,
            'analysis_id' => $analysis->id, 'pending_id' => null]);
        $session->save();
        $op->replicate()->forceFill(['id' => (string) Str::uuid(), 'session_id' => $session->id, 'status' => 'done'])->save();
    }

    #[DataProvider('corrections')]
    public function test_selected_objective_also_requires_exact_evidence(StarterObjective $objective, array $change, bool $eligible): void
    {
        [$from, $to, $right] = $change;
        $topic = ['starterObjective' => $objective->value, 'kind' => 'correction', 'sourceIndexes' => [0]];
        $segments = [['text' => $from, 'replacement' => $to, 'kind' => 'correction'], ['text' => $right, 'kind' => 'plain']];
        $this->assertSame($eligible ? $objective : null, StarterObjective::fromTopic($topic, $segments));
        $this->assertNull(StarterObjective::fromTopic([...$topic, 'kind' => 'optional'], $segments));
        $this->assertNull(StarterObjective::fromTopic([...$topic, 'sourceIndexes' => [0, 1]], $segments));
    }

    public static function corrections(): array
    {
        return [
            [StarterObjective::Destination, ['を', 'に', '行きます。'], true],
            [StarterObjective::Destination, ['京都を行った', '京都に行った', ''], true],
            [StarterObjective::Destination, ['を', 'に', '歩きます。'], false],
            [StarterObjective::Good, ['よいでした', '良かったです', ''], true],
            [StarterObjective::Good, ['いいでした', 'よかったです', ''], true],
            [StarterObjective::Adjective, ['良いでした', '良かったです', ''], false],
            [StarterObjective::Adjective, ['楽しいでした', '楽しかったです', ''], true],
            [StarterObjective::Negative, ['高くないでした', '高くなかったです', ''], true],
            [StarterObjective::Negative, ['見たくないでした', '見たくなかったです', ''], false],
            [StarterObjective::Negative, ['よくないでした', 'よくなかったです', ''], false],
        ];
    }
}
