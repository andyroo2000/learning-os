<?php

namespace App\Http\Requests\Study;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClozePilotAttemptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['action' => ['required', 'string', Rule::in(['reveal', 'report', 'bury', 'again', 'hard', 'good', 'easy'])]];
    }
}
