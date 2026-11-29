<?php

namespace App\Http\Requests\V1\Auth;

use App\Models\User;
use App\Rules\StrongPassword;
use Illuminate\Foundation\Http\FormRequest;

class ResetPasswordRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true; // Set to true to allow all requests, or add specific authorization logic
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string', 'same:confirm', new StrongPassword($this->passwordTokens())],
            'confirm' => ['required', 'string'],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function passwordTokens(): array
    {
        $email = is_string($this->input('email')) ? $this->input('email') : '';
        $mobile = $email !== ''
            ? User::query()->where('email', $email)->value('mobile')
            : null;

        return StrongPassword::forbiddenTokens($email, is_string($mobile) ? $mobile : null);
    }
}