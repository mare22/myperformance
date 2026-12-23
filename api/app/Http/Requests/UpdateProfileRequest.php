<?php

namespace App\Http\Requests;

use App\Enums\Locale;
use App\Enums\WeekStart;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /api/v1/user: any subset of name, locale, timezone, week_start. Anything else in the body
 * (email, password...) is ignored.
 */
class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'locale' => ['sometimes', 'required', Rule::enum(Locale::class)],
            'timezone' => ['sometimes', 'required', 'string', User::TIMEZONE_RULE],
            'week_start' => ['sometimes', 'required', Rule::enum(WeekStart::class)],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }
}
