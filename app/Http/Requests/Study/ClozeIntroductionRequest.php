<?php

namespace App\Http\Requests\Study;

use Illuminate\Foundation\Http\FormRequest;

class ClozeIntroductionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $cardId = $this->input('cardId');
        if (is_string($cardId)) {
            $this->merge(['cardId' => strtolower(trim($cardId))]);
        }
    }

    public function rules(): array
    {
        return ['cardId' => ['required', 'ulid']];
    }
}
