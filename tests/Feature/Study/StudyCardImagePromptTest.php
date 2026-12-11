<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\Actions\ProcessStudyCardDraftAction;
use App\Domain\Study\Enums\StudyCardCreationKind;
use App\Domain\Study\Models\StudyCardDraft;
use App\Domain\Study\Services\OpenAiStudyCardGenerator;
use App\Domain\Sync\Models\SyncFeedEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StudyCardImagePromptTest extends TestCase
{
    use RefreshDatabase;

    private const ANSWER = ['expression' => '会社', 'meaning' => 'company'];

    #[DataProvider('imageDrafts')]
    public function test_manual_image_drafts_keep_only_the_authored_front_and_retry_once(
        string $placement,
        array $prompt,
    ): void {
        Queue::fake();
        $image = $this->image($this->signIn());
        $draftId = $this->postJson('/api/study/card-drafts', [
            'creationKind' => 'production-image',
            'cardType' => 'production',
            'imagePlacement' => $placement,
            'prompt' => $prompt,
            'answer' => self::ANSWER,
        ])->assertCreated()->json('id');
        $this->mockImageGenerator();

        $draft = app(ProcessStudyCardDraftAction::class)->handle($draftId);
        $this->assertSame($prompt, $draft->prompt_json);
        $this->patchJson("/api/study/card-drafts/{$draftId}", [
            'prompt' => [...$prompt, 'cueImage' => $image],
            'answer' => $draft->answer_json,
            'previewImage' => $image,
            'expectedRevision' => $draft->revision,
        ])->assertOk()->assertJsonPath('status', 'ready');

        $url = "/api/study/card-drafts/{$draftId}/card";
        $request = ['id' => strtolower((string) Str::ulid())];
        $this->postJson($url, $request)->assertCreated()
            ->assertJsonPath('presentation.front.media.image.id', $image['id'])
            ->assertJsonPath('presentation.front.text', $prompt['cueText'] ?? null)
            ->assertJsonPath('presentation.front.hint', null)
            ->assertJsonPath('presentation.answer.meaning', 'company');
        $this->assertSame($prompt['cueText'] ?? '[Image]', Card::query()->sole()->front_text);

        $entryCount = SyncFeedEntry::query()->count();
        $this->postJson($url, $request)->assertOk()->assertJsonPath('id', $request['id']);
        $this->assertDatabaseCount('cards', 1);
        $this->assertDatabaseCount('sync_feed_entries', $entryCount);
    }

    public static function imageDrafts(): iterable
    {
        yield 'picture alone' => ['prompt', []];
        yield 'picture and free text' => ['both', ['cueText' => 'Where do you work?']];
    }

    public function test_a_picture_card_can_gain_and_clear_a_hint_without_losing_extension_data(): void
    {
        $image = $this->image($this->signIn());
        $prompt = ['cueImage' => $image, 'extra' => ['source' => 'import']];
        $created = $this->postJson('/api/study/cards', [
            'creationKind' => 'production-image',
            'cardType' => 'recognition',
            'prompt' => $prompt,
            'answer' => self::ANSWER,
        ])->assertCreated()->assertJsonPath('cardType', 'production')
            ->assertJsonPath('presentation.front.mode', 'media')
            ->assertJsonPath('presentation.front.text', null);
        $url = '/api/study/cards/'.$created->json('id');
        $hint = [
            'prompt' => [...$prompt, 'cueText' => 'Where do you work?'],
            'answer' => self::ANSWER,
            'expectedRevision' => $created->json('revision'),
        ];
        $edited = $this->patchJson($url, $hint)->assertOk()
            ->assertJsonPath('presentation.front.text', 'Where do you work?')
            ->assertJsonPath('presentation.front.media.image.id', $image['id']);
        $this->patchJson($url, $hint)->assertConflict();

        $cleared = $this->patchJson($url, [
            'prompt' => $prompt, 'answer' => self::ANSWER, 'expectedRevision' => $edited->json('revision'),
        ])->assertOk()->assertJsonPath('presentation.front.text', null)
            ->assertJsonPath('presentation.front.hint', null)
            ->assertJsonPath('prompt.extra.source', 'import');
        $card = Card::query()->sole();
        $this->assertSame('[Image]', $card->front_text);
        $this->assertEquals($prompt, $card->prompt_json);
        $entryCount = SyncFeedEntry::query()->count();
        $this->patchJson($url, ['prompt' => $prompt, 'answer' => self::ANSWER])
            ->assertOk()->assertJsonPath('revision', $cleared->json('revision'));
        $this->assertDatabaseCount('sync_feed_entries', $entryCount);
    }

    public function test_an_owned_image_can_replace_text_for_legacy_production_clients_only(): void
    {
        $image = $this->image($this->signIn());
        $image['id'] = strtoupper($image['id']);
        $payload = ['cardType' => 'production', 'prompt' => ['cueImage' => $image], 'answer' => self::ANSWER];
        $this->postJson('/api/study/cards', $payload)->assertCreated();
        $this->postJson('/api/study/cards', [...$payload, 'creationKind' => 'production-text'])
            ->assertUnprocessable()->assertJsonValidationErrors('prompt');
        $this->postJson('/api/study/cards', [...$payload, 'cardType' => 'recognition'])
            ->assertUnprocessable()->assertJsonValidationErrors('prompt');
        $this->postJson('/api/study/cards', [...$payload, 'answer' => ['notes' => null]])
            ->assertUnprocessable()->assertJsonValidationErrors('answer');
        $this->assertDatabaseCount('cards', 1);
    }

    #[DataProvider('invalidImageRefs')]
    public function test_an_unusable_picture_cannot_replace_required_text(array $overrides): void
    {
        $image = $this->image($this->signIn());
        $this->postJson('/api/study/cards', [
            'creationKind' => 'production-image',
            'prompt' => ['cueImage' => [...$image, ...$overrides]],
            'answer' => self::ANSWER,
        ])->assertUnprocessable()->assertJsonValidationErrors('prompt');
        $this->assertDatabaseCount('cards', 0);
    }

    public static function invalidImageRefs(): iterable
    {
        yield 'no id' => [['id' => null]];
        yield 'malformed id' => [['id' => ['bad']]];
        yield 'wrong kind' => [['mediaKind' => 'audio']];
        yield 'no route' => [['url' => " \n\t"]];
        yield 'external' => [['url' => 'https://example.com/example.jpg']];
        yield 'wrong asset' => [['url' => '/api/study/media/'.Str::ulid()]];
    }

    public function test_invalid_image_ownership_or_mime_type_rejects_writes_without_side_effects(): void
    {
        $user = $this->signIn();
        $otherImage = $this->image(User::factory()->create());
        $nonImage = $this->image($user, 'audio/mpeg');
        $card = Card::factory()->for($this->deckFor($user))->create([
            'card_type' => CardType::Production, 'prompt_json' => ['cueText' => 'company'],
        ]);
        $draft = StudyCardDraft::factory()->ready()->for($user)->create([
            'creation_kind' => StudyCardCreationKind::ProductionImage,
            'prompt_json' => ['cueImage' => $otherImage], 'answer_json' => self::ANSWER,
        ]);

        $this->postJson("/api/study/card-drafts/{$draft->id}/card", ['id' => (string) Str::ulid()])
            ->assertUnprocessable()->assertJsonValidationErrors('front_text');
        $this->assertNull($draft->refresh()->committed_card_id);
        foreach ([$otherImage, $nonImage] as $image) {
            $payload = ['prompt' => ['cueImage' => $image], 'answer' => self::ANSWER];
            $this->patchJson("/api/study/cards/{$card->id}", $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('prompt');
            $this->postJson('/api/study/cards', [...$payload, 'creationKind' => 'production-image'])
                ->assertUnprocessable()->assertJsonValidationErrors('prompt');
        }
        $this->assertSame(['cueText' => 'company'], $card->refresh()->prompt_json);
        $this->assertDatabaseCount('cards', 1);
        $this->assertDatabaseCount('sync_feed_entries', 0);
    }

    private function mockImageGenerator(): void
    {
        $this->mock(OpenAiStudyCardGenerator::class, function (MockInterface $mock): void {
            $mock->shouldReceive('generateJson')->once()->andReturn(json_encode([
                'prompt' => ['cueText' => 'company', 'cueMeaning' => 'company', 'text' => '会社'],
                'answer' => self::ANSWER,
                'imagePrompt' => 'An office building.',
            ], JSON_THROW_ON_ERROR));
        });
    }

    private function image(User $user, string $mimeType = 'image/webp'): array
    {
        $asset = MediaAsset::factory()->for($user)->create(['mime_type' => $mimeType]);

        return [
            'id' => $asset->id,
            'url' => "/api/study/media/{$asset->id}",
            'filename' => 'office.webp',
            'mediaKind' => 'image',
            'source' => 'generated',
        ];
    }
}
