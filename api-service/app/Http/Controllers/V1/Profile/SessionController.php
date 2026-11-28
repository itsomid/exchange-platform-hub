<?php

namespace App\Http\Controllers\V1\Profile;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\Profile\ActiveSessionCollection;
use App\Services\Auth\AccessTokenService;
use App\Services\Profile\ProfileService;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

class SessionController extends Controller
{
    public function __construct(
        private readonly ProfileService $profileService,
        private readonly AccessTokenService $accessTokenService,
    ) {}

    /**
     * @OA\Get(
     *     path="/api/v1/profile/sessions/active",
     *     summary="Get Active Sessions",
     *     description="Retrieve a list of active sessions for the authenticated user.",
     *     tags={"Profile"},
     *     security={{"sanctum": {}}},
     *
     *     @OA\Response(
     *         response=200,
     *         description="Active sessions retrieved successfully.",
     *
     *         @OA\JsonContent(
     *             type="array",
     *
     *             @OA\Items(ref="#/components/schemas/ActiveSession")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=401,
     *         description="Unauthorized",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="message", type="string", example="Unauthenticated.")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=500,
     *         description="Server error",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="message", type="string", example="An error occurred while fetching active sessions.")
     *         )
     *     )
     * )
     */
    public function active()
    {
        $current = auth()->user()?->currentAccessToken();

        return new ActiveSessionCollection(
            $this->profileService->getActiveSessions(
                (int) auth()->id(),
                $current instanceof PersonalAccessToken ? $current->id : null,
            )
        );
    }

    /**
     * @OA\Delete(
     *     path="/api/v1/profile/sessions/{tokenId}",
     *     summary="Revoke one session",
     *     tags={"Profile"},
     *     security={{"sanctum": {}}},
     *
     *     @OA\Parameter(name="tokenId", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=200, description="Session revoked"),
     *     @OA\Response(response=404, description="Session does not belong to this user")
     * )
     */
    public function destroy(int $tokenId): Response
    {
        $revoked = $this->accessTokenService->revokeToken(auth()->user(), $tokenId);

        if (! $revoked) {
            return response([
                'message' => __('auth.session.not_found'),
            ], Response::HTTP_NOT_FOUND);
        }

        return response([
            'message' => __('auth.session.revoked'),
        ], Response::HTTP_OK);
    }

    /**
     * @OA\Delete(
     *     path="/api/v1/profile/sessions/others",
     *     summary="Revoke every session except the current one",
     *     tags={"Profile"},
     *     security={{"sanctum": {}}},
     *
     *     @OA\Response(response=200, description="Other sessions revoked")
     * )
     */
    public function destroyOthers(): Response
    {
        $this->accessTokenService->revokeOtherTokens(auth()->user());

        return response([
            'message' => __('auth.session.others_revoked'),
        ], Response::HTTP_OK);
    }
}
