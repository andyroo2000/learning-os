<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Services\PracticeProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PracticeProviderTest extends TestCase
{
    public function test_preparing_another_question_generates_only_the_exercise_and_reuses_the_reviewed_teaching(): void
    {
        config(['services.openai.api_key' => 'test', 'services.openai.base_url' => 'https://example.test']);
        $lesson = PracticeFixture::lesson();
        Http::fake(['*' => Http::response(['status' => 'completed', 'output' => [['type' => 'message',
            'content' => [['type' => 'output_text', 'text' => json_encode(['exercise' => $lesson['exercise']])]]]]])]);
        $result = (new PracticeProvider)->generate('lesson', ['input' => ['action' => 'another'], 'teaching' => $lesson['teaching']]);
        $this->assertEquals($lesson, $result);
        Http::assertSent(fn (Request $request) => $request['text']['format']['schema']['required'] === ['exercise']);
    }
}
