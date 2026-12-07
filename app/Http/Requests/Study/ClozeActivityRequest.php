<?php

namespace App\Http\Requests\Study;

use Illuminate\Foundation\Http\FormRequest;

class ClozeActivityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['kind' => ['required', 'in:preview,audio,practice'], 'cardId' => ['sometimes', 'ulid'],
            'contextId' => ['sometimes', 'nullable', 'ulid']];
    }
}
