<?php

namespace App\Http\Requests\Study;

use Illuminate\Foundation\Http\FormRequest;

class ClozeContextRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'expectedVersion' => ['required', 'integer', 'min:0'],
            'action' => ['required', 'string', 'in:save,publish,disable,remove,enable,preview,copy'],
            'content' => ['required_if:action,save', 'array'],
            'sourceCardId' => ['required_if:action,copy', 'string', 'ulid'],
            'sourceRevision' => ['required_if:action,copy', 'integer', 'min:0'],
            'sameSenseConfirmed' => ['exclude_unless:action,copy', 'required', 'accepted'],
            'audioMatchesConfirmed' => ['required_if:action,copy', 'boolean'],
            'retireSource' => ['exclude_unless:action,publish', 'sometimes', 'boolean'],
            'expectedPolicyVersion' => ['exclude_unless:action,publish', 'exclude_unless:retireSource,true', 'required', 'integer', 'min:0'],
            'retireSameSenseConfirmed' => ['exclude_unless:action,publish', 'exclude_unless:retireSource,true', 'required', 'accepted'],
            'previewId' => ['required_if:action,preview', 'string', 'ulid'],
        ];
    }
}
