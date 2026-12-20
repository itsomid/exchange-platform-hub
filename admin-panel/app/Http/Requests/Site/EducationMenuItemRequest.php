<?php

namespace App\Http\Requests\Site;

use App\Data\EducationMenuIcons;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EducationMenuItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:160'],
            'url' => ['required', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail): void {
                $url = trim((string) $value);
                if (str_starts_with($url, '/')) {
                    return;
                }
                if (filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $url)) {
                    return;
                }
                $fail('آدرس باید یک لینک http/https یا مسیر داخلی باشد.');
            }],
            'icon' => ['required', 'string', Rule::in(EducationMenuIcons::keys())],
            'is_active' => ['sometimes', 'boolean'],
            'open_in_new_tab' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'is_active' => $this->boolean('is_active'),
            'open_in_new_tab' => $this->boolean('open_in_new_tab'),
        ]);
    }
}
