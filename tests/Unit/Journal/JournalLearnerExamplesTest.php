<?php

namespace Tests\Unit\Journal;

use App\Domain\Journal\Enums\JournalFeedbackLevel;
use App\Domain\Journal\Services\GenerateJournalFeedback;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class JournalLearnerExamplesTest extends TestCase
{
    // Synthetic responses exercise the provider contract, not the model's judgment.
    #[DataProvider('examples')]
    public function test_preserves_readings_meaning_and_register(JournalFeedbackLevel $level, string $body, string $reading, ?array $correction = null): void
    {
        [$replacement, $why] = $correction ?? [null, null];
        config(['services.openai.api_key' => 'fixture']);
        $output = CompactFeedbackFixture::result();
        $output['title'] = '日記';
        $output['segments'] = [[
            'reading' => $reading,
            'kind' => $replacement === null ? 'plain' : 'correction',
            'suggestionReading' => $replacement,
            'replacementReading' => $replacement,
            'explanationReading' => $why,
        ]];
        Http::fake(['*' => Http::response(['status' => 'completed', 'output' => [[
            'type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($output, JSON_THROW_ON_ERROR)]],
        ]]])]);
        $result = app(GenerateJournalFeedback::class)->handle($body, ['feedbackLevel' => $level->value]);
        $this->assertSame($body, $result['segments'][0]['text']);
        $this->assertSame($replacement ?? $reading, $result['correctedReading']);
        $this->assertSame($why, $result['segments'][0]['explanation']);
        Http::assertSent(fn (Request $request) => $request['store'] === false
            && str_contains($request['input'][0]['content'], $level->name.' feedback')
            && $request['text']['format']['schema']['properties']['segments']['items']['properties']['kind']['enum'] === $level->segmentKinds()
            && json_decode($request['input'][1]['content'], true)['body'] === $body);
    }

    public static function examples(): iterable
    {
        foreach (JournalFeedbackLevel::cases() as $level) {
            yield $level->name.' location' => [$level, '昨日、図書館に本を借りました。', '昨日[きのう]、図書館[としょかん]に本[ほん]を借[か]りました。',
                ['昨日[きのう]、図書館[としょかん]で本[ほん]を借[か]りました。', 'Use で for the place where the borrowing happened.']];
            yield $level->name.' destination and purpose' => [$level, '昨日、図書館に本を借りに行きました。', '昨日[きのう]、図書館[としょかん]に本[ほん]を借[か]りに行[い]きました。'];
            yield $level->name.' casual' => [$level, '今日は疲れた。もう寝る。', '今日[きょう]は疲[つか]れた。もう寝[ね]る。'];
            yield $level->name.' completed' => [$level, '今日はもう少し勉強しました。', '今日[きょう]はもう少[すこ]し勉強[べんきょう]しました。'];
            yield $level->name.' Tokyo' => [$level, '一昨日、日本橋で友達に会った。', '一昨日[おととい]、日本橋[にほんばし]で友達[ともだち]に会[あ]った。'];
            yield $level->name.' Osaka' => [$level, '一昨日、日本橋で友達に会った。', '一昨日[おととい]、日本橋[にっぽんばし]で友達[ともだち]に会[あ]った。'];
            yield $level->name.' paragraphs' => [$level, "Alexと散歩した。🙂\n\nまた、また行こう。", "Alexと散歩[さんぽ]した。🙂\n\nまた、また行[い]こう。"];
        }
    }
}
