<?php

use App\Domain\Study\Results\DailyAudioLearningAtom;
use App\Domain\Study\Services\DailyAudioDrillEnhancer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function validScore(mixed $score): bool
{
    $numeric = is_float($score) || is_int($score);

    return $numeric && $score >= 0 && $score <= 1;
}

function mismatch(array $questions, string $japanese, string $english): bool
{
    $response = Http::withToken(config('journal.jev_key'))->withoutRedirecting()->timeout(8)
        ->post(config('journal.jev_endpoint'), [
            'model' => config('journal.jev_model'), 'state' => compact('japanese', 'english'), 'questions' => $questions,
        ])->throw();
    $scores = [];
    foreach (array_keys($questions) as $name) {
        $score = $response->json("answers.$name.noul");
        if (! validScore($score)) {
            throw new RuntimeException("Missing or invalid $name score.");
        }
        $scores[$name] = $score;
    }

    return $scores['cues'] >= .85 || $scores['contrast'] >= .90;
}

function freshPairs(): array
{
    $atoms = collect([
        ['間に合う', '間[ま]に合[あ]う', 'to arrive in time'],
        ['貸す', '貸[か]す', 'to lend'],
        ['忘れる', '忘[わす]れる', 'to forget'],
    ])->map(fn ($seed, $i) => new DailyAudioLearningAtom(
        "eval-$i", 'vocab', $seed[0], $seed[1], $seed[2], null, null, null, null
    ));
    $sets = app(DailyAudioDrillEnhancer::class)->enhance($atoms);
    $pairs = [];
    foreach ($atoms as $atom) {
        $set = $sets[$atom->cardId] ?? null;
        $hasAnchor = filled($set?->exampleJp) && filled($set?->exampleEn);
        if (! $hasAnchor || empty($set->variations)) {
            throw new RuntimeException("Missing generated anchor or variations for $atom->cardId.");
        }
        $pairs[] = [$set->exampleJp, $set->exampleEn];
        foreach ($set->variations as $variation) {
            $pairs[] = [$variation->japanese, $variation->english];
        }
    }

    return $pairs;
}

if (blank(config('journal.jev_key')) || blank(config('services.openai.api_key'))) {
    throw new RuntimeException('Set JOURNAL_JEV_API_KEY and OPENAI_API_KEY before running the live evaluation.');
}
$questions = json_decode(file_get_contents(__DIR__.'/questions.json'), true, flags: JSON_THROW_ON_ERROR);
$controls = json_decode(file_get_contents(__DIR__.'/controls.json'), true, flags: JSON_THROW_ON_ERROR);
$failures = 0;
foreach ($controls as [$japanese, $english, $expected]) {
    if (mismatch($questions, $japanese, $english) !== $expected) {
        echo "Control failed: $japanese / $english\n";
        $failures++;
    }
}
foreach (freshPairs() as [$japanese, $english]) {
    $flag = mismatch($questions, $japanese, $english);
    printf("%s %s / %s\n", $flag ? 'REVIEW' : 'OK', $japanese, $english);
    $failures += (int) $flag;
}
if ($failures) {
    exit(1);
}
echo "Review the printed pairs before saving this baseline:\n";
echo json_encode([
    'enhancer_sha256' => hash_file('sha256', app_path('Domain/Study/Services/DailyAudioDrillEnhancer.php')),
    'model' => config('services.openai.daily_audio_model'),
    'effort' => config('services.openai.daily_audio_reasoning_effort'),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
