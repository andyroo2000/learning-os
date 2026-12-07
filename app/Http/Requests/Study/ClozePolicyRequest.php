<?php

namespace App\Http\Requests\Study;

use Illuminate\Foundation\Http\FormRequest;

class ClozePolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'expectedVersion' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'settings' => ['required', 'array:path,unlockAfter,replaceMeaning,replaceAudio,keepListening,keepMeaning,separationHours,enabled,roles'],
            'settings.path' => ['sometimes', 'in:production_first,recognition_first,keep_both'],
            'settings.unlockAfter' => ['sometimes', 'in:successful_retrieval,guru,master'],
            'settings.replaceMeaning' => ['sometimes', 'boolean'],
            'settings.replaceAudio' => ['sometimes', 'boolean'],
            'settings.keepListening' => ['sometimes', 'boolean'],
            'settings.keepMeaning' => ['sometimes', 'boolean'],
            'settings.enabled' => ['sometimes', 'boolean'],
            'settings.separationHours' => ['sometimes', 'integer', 'min:24', 'max:168'],
            'settings.roles' => ['sometimes', 'array', 'max:100'],
            'settings.roles.*' => ['required', 'in:audio,meaning,reading,comprehension,duplicate_production'],
        ];
    }
}
