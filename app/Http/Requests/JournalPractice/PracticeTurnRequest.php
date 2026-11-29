<?php

namespace App\Http\Requests\JournalPractice;

use App\Domain\JournalPractice\Support\PracticeInput;
use Illuminate\Foundation\Http\FormRequest;

class PracticeTurnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return PracticeInput::rules();
    }
}
