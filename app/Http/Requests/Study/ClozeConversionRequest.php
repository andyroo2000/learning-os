<?php

namespace App\Http\Requests\Study;

use Illuminate\Foundation\Http\FormRequest;

class ClozeConversionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['definition' => ['required', 'array'], 'sameSenseConfirmed' => ['required', 'accepted']];
    }
}
