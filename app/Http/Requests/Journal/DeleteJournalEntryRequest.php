<?php

namespace App\Http\Requests\Journal;

use Illuminate\Foundation\Http\FormRequest;

class DeleteJournalEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'expectedVersion' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'expectedConversationRevision' => ['sometimes', 'required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
        ];
    }
}
