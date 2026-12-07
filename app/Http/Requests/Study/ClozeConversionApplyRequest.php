<?php

namespace App\Http\Requests\Study;

use Illuminate\Foundation\Http\FormRequest;

class ClozeConversionApplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['previewId' => ['required_with:previewedAt', 'ulid'],
            'previewedAt' => ['required_with:previewId', 'string', 'max:40']];
    }
}
