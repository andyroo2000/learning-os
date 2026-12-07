<?php

namespace App\Http\Requests\Study;

use App\Domain\Study\ClozePilot\ClozePlaybackInput;
use Illuminate\Foundation\Http\FormRequest;

class ClozePlaybackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ClozePlaybackInput::rules();
    }
}
