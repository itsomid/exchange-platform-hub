<?php

namespace App\Http\Controllers\V1\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\AccessTokenService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LogoutController extends Controller
{
    public function __construct(private readonly AccessTokenService $accessTokenService) {}

    /**
     * @OA\Post(
     *     path="/api/v1/auth/logout",
     *     summary="Log out the current session",
     *     description="Deletes the Sanctum token used for this request. Other sessions of the same user stay valid.",
     *     tags={"Auth"},
     *     security={{"sanctum": {}}},
     *
     *     @OA\Response(
     *         response=200,
     *         description="Current token deleted.",
     *
     *         @OA\JsonContent(@OA\Property(property="message", type="string", example="خروج شما با موفقیت انجام شد."))
     *     ),
     *
     *     @OA\Response(response=401, description="Unauthenticated")
     * )
     */
    public function __invoke(Request $request): Response
    {
        $this->accessTokenService->revokeCurrentToken($request->user());

        return response([
            'message' => __('auth.logout.success'),
        ], Response::HTTP_OK);
    }
}
