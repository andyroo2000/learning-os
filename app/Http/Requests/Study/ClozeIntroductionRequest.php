<?php

namespace App\Http\Requests\Study;

use App\Domain\Study\ClozeIntroduction\ClozeLessonScopeInput;
use Illuminate\Foundation\Http\FormRequest;

class ClozeIntroductionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('scope')) {
            $this->merge(['scope' => ClozeLessonScopeInput::normalize($this->input('scope'))]);
        }
        $cardId = $this->input('cardId');
        if (is_string($cardId)) {
            $this->merge(['cardId' => strtolower(trim($cardId))]);
        }
    }

    public function rules(): array
    {
        return ['cardId' => ['required', 'ulid'], ...ClozeLessonScopeInput::rules()];
    }
}
