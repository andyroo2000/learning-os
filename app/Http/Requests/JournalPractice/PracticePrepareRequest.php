<?php

namespace App\Http\Requests\JournalPractice;

use App\Support\Identifiers\CanonicalUlid;
use Illuminate\Foundation\Http\FormRequest;

class PracticePrepareRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $id = $this->input('analysisId');
        if (is_string($id)) {
            $this->merge(['analysisId' => CanonicalUlid::normalize($id)]);
        }
    }

    public function rules(): array
    {
        return ['analysisId' => ['required', 'ulid']];
    }
}
