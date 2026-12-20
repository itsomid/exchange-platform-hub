<?php

namespace App\Http\Controllers\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\Auth\AccessTokenResource;
use App\Models\User;
use App\Services\Auth\AccessTokenService;
use App\Services\Auth\DTO\GenerateTokenRequestDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Swaps the one-time code made by admin-panel's "login as user" button for an access token.
 */
class LoginAsUserController extends Controller
{
    private const TOKEN_MINUTES = 14400;

    public function __construct(private readonly AccessTokenService $accessTokenService) {}

    public function __invoke(Request $request): Response
    {
        $hash = hash('sha256', $request->validate(['code' => ['required', 'string']])['code']);

        // The update itself claims the code, so two simultaneous requests cannot both use it.
        $claimed = DB::table('user_login_codes')
            ->where('code_hash', $hash)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['used_at' => now()]);

        if ($claimed !== 1) {
            return response(['message' => __('auth.login_code.invalid')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user = User::findOrFail(DB::table('user_login_codes')->where('code_hash', $hash)->value('user_id'));

        $token = $this->accessTokenService->generateToken(
            resolve(GenerateTokenRequestDTO::class)
                ->setUser($user)
                ->setTokenName('login_as_user')
                ->setIpAddress($request->ip())
                ->setUserAgent((string) $request->userAgent())
                ->setExpirationDate(now()->addMinutes(self::TOKEN_MINUTES))
        );

        return response(['data' => ['token' => new AccessTokenResource($token)]]);
    }
}
