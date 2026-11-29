<?php

namespace App\Http\Requests\V1\Profile;

use App\Rules\StrongPassword;
use Illuminate\Foundation\Http\FormRequest;

class ChangePasswordRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @OA\Schema(
     *      schema="ChangePasswordRequest",
     *      type="object",
     *      required={"old_password", "new_password", "confirm"},
     *
     *      @OA\Property(
     *          property="old_password",
     *          type="string",
     *          description="The current password of the user.",
     *          example="oldPassword123"
     *      ),
     *      @OA\Property(
     *          property="new_password",
     *          type="string",
     *          description="The new password. At least 8 characters with upper and lower case, a number, a special character, and no simple patterns.",
     *          example="Nq7!vR2#mKxp"
     *      ),
     *      @OA\Property(
     *          property="confirm",
     *          type="string",
     *          description="Repeat of the new password.",
     *          example="Nq7!vR2#mKxp"
     *      )
     *  )
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'old_password' => ['required', 'string'],
            'confirm' => ['required', 'string'],
            'new_password' => [
                'required',
                'string',
                'different:old_password',
                'same:confirm',
                new StrongPassword(StrongPassword::forbiddenTokens(
                    $this->user()?->email,
                    $this->user()?->mobile,
                )),
            ],
        ];
    }
}
