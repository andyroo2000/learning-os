<?php

namespace App\Http\Requests\Study;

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
        return ['cardId' => ['required_if:lesson,true', 'ulid'], 'lesson' => ['sometimes', 'boolean']];
    }

    public function cardId(): ?string
    {
        $id = $this->validated('cardId');

        return $id === null ? null : CanonicalUlid::normalize($id);
    }
}
