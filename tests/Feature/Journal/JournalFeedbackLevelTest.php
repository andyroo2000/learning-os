<?php

namespace Tests\Feature\Journal;

use App\Domain\Journal\Actions\CreateJournalConversationEntry;
use App\Domain\Journal\Actions\ProcessJournalAnalysis;
use App\Domain\Journal\Actions\ProcessJournalClarification;
use App\Domain\Journal\Actions\SaveJournalTutor;
use App\Domain\Journal\Actions\StartJournalAnalysis;
use App\Domain\Journal\Enums\JournalFeedbackLevel;
use App\Domain\Journal\Models\JournalAnalysis;
use App\Domain\Journal\Models\JournalClarification;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Journal\Models\JournalReply;
use App\Domain\Journal\Services\GenerateJournalFeedback;
use App\Domain\Journal\Support\JournalCompactFeedback;
use App\Domain\Journal\Support\JournalConversationContext;
use App\Domain\Journal\Support\JournalFeedbackContext;
use App\Domain\Journal\Support\JournalQuestions;
use App\Domain\Journal\Support\JournalReplyContext;
use App\Jobs\AnalyzeJournalEntry;
use App\Jobs\ClarifyJournalEntry;
use App\Jobs\RenderJournalQuestionAudio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Unit\Journal\CompactFeedbackFixture;
use Tests\Unit\Journal\JournalCompactFeedbackTest;
use Tests\Unit\Journal\JournalFeedbackFixture;

final class JournalFeedbackLevelTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = '映画を見ますた。';

    public function test_changing_level_discards_prepared_feedback_and_refreshes_the_prompt_and_schema(): void
    {
        Bus::fake([RenderJournalQuestionAudio::class]);
        config(['services.openai.api_key' => 'test']);
        $entry = JournalEntry::factory()->create(['body' => self::BODY]);
        $state = JournalClarification::factory()->create(['entry_id' => $entry->id, 'source_body' => self::BODY]);
        Http::fakeSequence()->push(JournalCompactFeedbackTest::response([
            'resolved' => true, 'question' => null, 'confirmedMeaning' => '', 'feedback' => CompactFeedbackFixture::result(),
        ]))->push(JournalCompactFeedbackTest::response(CompactFeedbackFixture::result()));

        $save = app(SaveJournalTutor::class);
        $save->handle($entry->user_id, ['feedbackLevel' => 'thorough']);
        (new ClarifyJournalEntry($state->id, 0))->handle(app(ProcessJournalClarification::class));
        $this->assertNotNull($state->fresh()->prepared_feedback);
        $save->handle($entry->user_id, ['feedbackLevel' => 'gentle']);
        $analysis = app(StartJournalAnalysis::class)->handle($entry->user_id, $entry->id, 1, $state->id);
        (new AnalyzeJournalEntry($analysis->id))->handle(app(ProcessJournalAnalysis::class));

        Http::assertSentCount(2);
        $this->assertSame('ready', $analysis->fresh()->status->value);
        $combined = Http::recorded()[0][0];
        $feedback = Http::recorded()[1][0];
        $this->assertStringContainsString('Thorough feedback', $combined['input'][0]['content']);
        $this->assertStringContainsString('Gentle feedback', $feedback['input'][0]['content']);
        $schema = $combined['text']['format']['schema']['properties']['feedback']['anyOf'][0];
        $this->assertSame(['plain', 'correction', 'optional'], $this->kinds($schema));
        $this->assertSame(['plain', 'correction'], $this->kinds($feedback['text']['format']['schema']));
    }

    private function kinds(array $schema): array
    {
        return $schema['properties']['segments']['items']['properties']['kind']['enum'];
    }

    public function test_balanced_is_default_and_explanations_always_adapt(): void
    {
        config(['services.openai.api_key' => 'test']);
        Http::fakeSequence()->push(JournalCompactFeedbackTest::response(CompactFeedbackFixture::result()));
        app(GenerateJournalFeedback::class)->handle(self::BODY);
        $request = Http::recorded()[0][0];
        $this->assertStringContainsString('Balanced feedback', $request['input'][0]['content']);
        $this->assertStringContainsString('Always adapt explanations', $request['input'][0]['content']);
        $this->assertContains('optional', $this->kinds($request['text']['format']['schema']));
    }

    public function test_gentle_rejects_out_of_contract_optional_changes(): void
    {
        $feedback = CompactFeedbackFixture::result();
        $feedback['segments'][0]['kind'] = 'optional';
        $this->expectException(ValidationException::class);
        JournalCompactFeedback::validated(self::BODY, $feedback, JournalFeedbackLevel::Gentle);
    }

    public function test_recent_writing_includes_only_counts_from_the_owners_submitted_originals(): void
    {
        $entry = JournalEntry::factory()->create();
        $own = ['user_id' => $entry->user_id];
        $deleted = JournalEntry::factory()->create($own);
        $other = JournalEntry::factory()->create();
        foreach ([$other, $deleted, $entry] as $excluded) {
            JournalAnalysis::factory()->for($excluded, 'entry')->create(['status' => 'ready', 'source_body' => '秘密。']);
        }
        $deleted->delete();
        $this->assertSame([], JournalFeedbackContext::forEntry($entry));
        $submitted = JournalEntry::factory()->create([...$own, 'body' => 'New draft']);
        JournalAnalysis::factory()->for($submitted, 'entry')->create(['status' => 'ready', 'source_body' => "雨だ。\n寒い！"]);
        JournalAnalysis::factory()->for($submitted, 'entry')->create(['source_version' => 2, 'source_body' => 'Pending']);
        JournalEntry::factory()->create([...$own, 'body' => 'Private draft']);
        $this->assertSame(['recentWriting' => ['entries' => 1, 'characters' => 6, 'sentences' => 2, 'kanji' => 2]],
            JournalFeedbackContext::forEntry($entry));
    }

    public function test_recent_writing_is_bounded_and_uses_each_diary_once(): void
    {
        $entry = JournalEntry::factory()->create();
        foreach (range(1, 4) as $day) {
            $sample = JournalEntry::factory()->create(['user_id' => $entry->user_id, 'entry_date' => '2026-11-0'.$day]);
            JournalAnalysis::factory()->for($sample, 'entry')->create(['status' => 'ready', 'source_body' => '古い文。']);
            JournalAnalysis::factory()->for($sample, 'entry')->create(['status' => 'ready', 'source_version' => 2, 'source_body' => str_repeat('あ', $day)]);
        }
        JournalEntry::factory()->count(3)->create(['user_id' => $entry->user_id, 'entry_date' => '2026-11-14']);
        $this->assertSame(['entries' => 3, 'characters' => 9, 'sentences' => 3, 'kanji' => 0],
            JournalFeedbackContext::forEntry($entry)['recentWriting']);
    }

    public function test_both_kinds_of_follow_up_use_current_level_without_rewriting_prior_feedback(): void
    {
        $root = JournalEntry::factory()->create(['body' => self::BODY]);
        $analysis = JournalAnalysis::factory()->for($root, 'entry')->create([
            'source_body' => self::BODY, 'status' => 'ready', 'result' => JournalFeedbackFixture::result(),
        ]);
        $question = JournalQuestions::record($analysis);
        $entry = app(CreateJournalConversationEntry::class)->handle($root->user_id, $root->id, [
            'id' => (string) Str::ulid(), 'questionId' => $question->id, 'body' => '楽しかった。',
        ]);
        $reply = JournalReply::factory()->create(['analysis_id' => $analysis->id]);
        app(SaveJournalTutor::class)->handle($root->user_id, ['feedbackLevel' => 'thorough']);
        $context = JournalConversationContext::forEntry($entry);
        $this->assertSame('thorough', $context['feedbackLevel']);
        $this->assertSame('conversation', $context['mode']);
        $this->assertArrayNotHasKey('recentWriting', $context);
        $this->assertSame('thorough', JournalReplyContext::forReply($reply, $analysis)['feedbackLevel']);
        $this->assertSame(JournalFeedbackFixture::result(), $analysis->fresh()->result);
    }
}
