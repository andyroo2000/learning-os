<?php

namespace App\Http\Requests\Study;

use App\Domain\Study\ClozePilot\ClozeReportInput;
use Illuminate\Foundation\Http\FormRequest;

class ClozeReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ClozeReportInput::rules();
    }
}
