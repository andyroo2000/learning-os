<?php

namespace App\Http\Requests\Study;

use App\Domain\Study\ClozeIntroduction\ClozeLessonScopeInput;
use App\Support\Identifiers\CanonicalUlid;
use Illuminate\Foundation\Http\FormRequest;

class ClozePilotBeginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['cardId' => ['required_if_accepted:lesson', 'ulid'], 'lesson' => ['sometimes', 'boolean'], ...ClozeLessonScopeInput::rules()];
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('scope')) {
            $this->merge(['scope' => ClozeLessonScopeInput::normalize($this->input('scope'))]);
        }
    }

    public function lesson(): bool
    {
        return (bool) $this->validated('lesson', false);
    }

    public function cardId(): ?string
    {
        $id = $this->validated('cardId');

        return $id === null ? null : CanonicalUlid::normalize($id);
    }
}
