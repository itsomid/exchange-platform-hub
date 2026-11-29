<?php

use App\Rules\StrongPassword;
use Illuminate\Support\Facades\Validator;

uses(Tests\TestCase::class);

function validatePassword(string $password, array $tokens = []): \Illuminate\Validation\Validator
{
    return Validator::make(
        ['password' => $password],
        ['password' => ['required', 'string', new StrongPassword($tokens)]]
    );
}

it('accepts a password that meets every requirement', function () {
    expect(validatePassword('Zt4$bnVc!eYq')->fails())->toBeFalse();
});

it('rejects a password shorter than 8 characters', function () {
    $validator = validatePassword('Zt4$bnV');

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('password'))->toBe(__('validation.password_requirements.length'));
});

it('rejects simple patterns such as 1234 and password', function () {
    expect(validatePassword('Password1234!')->fails())->toBeTrue();
});

it('rejects a password that contains the email name', function () {
    $validator = validatePassword('Zt4$omid!eYqX', StrongPassword::forbiddenTokens('omid@example.com'));

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('password'))->toBe(__('validation.password_personal'));
});

it('rejects a password that contains the mobile number', function () {
    expect(validatePassword('Zt4$09127654321!', ['09127654321'])->fails())->toBeTrue();
});

it('ignores personal values shorter than 4 characters', function () {
    expect(StrongPassword::forbiddenTokens('ab@example.com', '091'))->toBe([]);
});
