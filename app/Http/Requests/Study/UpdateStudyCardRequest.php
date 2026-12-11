<?php

namespace App\Http\Requests\Study;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Support\StudyCardAudioRecognition;
use App\Domain\Study\Support\StudyCardImagePrompt;
use App\Domain\Study\Support\StudyCardPayloadText;
use App\Http\Requests\Study\Concerns\ValidatesStudyCardPayloads;
use App\Http\Requests\Study\Concerns\ValidatesVocabVariantMetadata;
use App\Http\Support\AuthenticatedUser;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class UpdateStudyCardRequest extends FormRequest
{
    use ValidatesStudyCardPayloads;
    use ValidatesVocabVariantMetadata;

    private ?Card $studyCard = null;

    protected function prepareForValidation(): void
    {
        $normalized = [];

        $this->mergeNormalizedVocabVariantMetadataForValidation($normalized);

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    public function authorize(): bool
    {
        $user = $this->user();
        $cardId = (string) $this->route('cardId');

        if ($user === null) {
            // Authentication middleware returns 401 first; keep this request invariant explicit
            // if the route middleware is ever changed.
            throw new AuthenticationException;
        }

        $this->studyCard = Card::query()
            ->ownedByActiveDeck(AuthenticatedUser::id($this))
            ->whereClientIdentifier($cardId)
            ->first();

        if ($this->studyCard === null) {
            // Hide missing, cross-user, deleted-card, and deleted-deck resources behind the same 404.
            throw new NotFoundHttpException('Study card not found.');
        }

        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            ...$this->studyCardPayloadRules(),
            'expectedRevision' => ['sometimes', 'nullable', 'integer', 'min:0'],
            ...$this->variantMetadataRules(),
        ];
    }

    public function after(): array
    {
        return [$this->studyCardPayloadAfterValidator(fallbackFrontText: $this->mediaFrontText(...))];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->studyCardPayloadMessages(),
            ...$this->variantMetadataMessages(),
        ];
    }

    public function studyCard(): Card
    {
        if ($this->studyCard === null) {
            throw new LogicException('studyCard() called before authorize() resolved the card.');
        }

        return $this->studyCard;
    }

    public function expectedRevision(): ?int
    {
        $value = $this->validated('expectedRevision');

        return $value === null ? null : (int) $value;
    }

    /** @param array<string, mixed> $data */
    private function mediaFrontText(array $data): ?string
    {
        $card = $this->studyCard();
        if ($card->card_type === CardType::Production) {
            return StudyCardImagePrompt::fallbackText(AuthenticatedUser::id($this), $data['prompt']);
        }

        $existing = $card->prompt_json;
        if (! is_array($existing) || ! StudyCardAudioRecognition::hasAudioOnlyPrompt($card, $existing)) {
            return null;
        }

        // Match draft commit on existing audio-only cards. When the answer is missing,
        // its independent required rule owns the validation error.
        return StudyCardAudioRecognition::hasAudioOnlyPrompt($card, $data['prompt'])
            ? StudyCardPayloadText::backText($data['answer']) ?? $card->front_text
            : null;
    }
}
