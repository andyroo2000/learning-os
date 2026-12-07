<?php

namespace App\Http\Requests\Study;

use Illuminate\Foundation\Http\FormRequest;

class ClozeContextGenerationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['id' => ['required', 'string', 'ulid'], 'expectedVersion' => ['required', 'integer', 'min:0'],
            'kind' => ['required', 'string', 'in:speech,reading']];
    }
}
