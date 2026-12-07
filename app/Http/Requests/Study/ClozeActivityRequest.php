<?php

namespace App\Http\Requests\Study;

use App\Domain\Study\ClozePilot\ClozeActivityInput;
use Illuminate\Foundation\Http\FormRequest;

class ClozeActivityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ClozeActivityInput::rules();
    }
}
