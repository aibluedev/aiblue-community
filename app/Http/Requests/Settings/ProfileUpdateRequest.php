<?php

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Platform\Localization\LanguagePacks;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    use ProfileValidationRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [...$this->profileRules($this->user()->id), 'phone' => ['nullable', 'string', 'max:40'], 'country' => ['nullable', 'string', 'size:2'], 'language' => ['sometimes', Rule::in(array_unique([...array_column(app(LanguagePacks::class)->enabled(), 'locale'), $this->user()->language]))], 'management_version' => ['sometimes', 'integer'], 'custom' => ['sometimes', 'array', 'max:40']];
    }
}
