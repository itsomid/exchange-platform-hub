<?php

namespace App\Http\Controllers\V1\Market;

use App\Models\CoinPriceVote;
use App\Models\Market;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class CoinPriceVoteController
{
    public function show(Request $request): JsonResponse
    {
        $symbol = strtoupper(trim((string) $request->query('symbol')));
        if ($symbol === '' || strlen($symbol) > 20) {
            return response()->json(['message' => 'نماد ارز نامعتبر است.'], 422);
        }

        return response()->json([
            'data' => $this->summary(
                $symbol,
                $this->userFromRequest($request),
                $request->query('voter_token'),
            ),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'symbol' => ['required', 'string', 'max:20'],
            'direction' => ['required', 'in:up,down'],
            'voter_token' => ['nullable', 'uuid'],
        ]);

        $symbol = strtoupper($data['symbol']);
        $exists = Market::query()
            ->where('is_active', true)
            ->where('base_currency', $symbol)
            ->where('quote_currency', 'USDT')
            ->exists();

        if (! $exists) {
            return response()->json(['message' => 'این ارز در بازار تتری پیدا نشد.'], 422);
        }

        $user = $this->userFromRequest($request);
        $token = $data['voter_token'] ?? null;

        if ($user) {
            if ($token) {
                CoinPriceVote::query()
                    ->where('symbol', $symbol)
                    ->whereNull('user_id')
                    ->where('voter_token', $token)
                    ->delete();
            }

            CoinPriceVote::query()->updateOrCreate(
                ['symbol' => $symbol, 'user_id' => $user->id],
                ['direction' => $data['direction'], 'voter_token' => null],
            );
        } else {
            $token = $token ?: (string) str()->uuid();
            CoinPriceVote::query()->updateOrCreate(
                ['symbol' => $symbol, 'voter_token' => $token],
                ['direction' => $data['direction'], 'user_id' => null],
            );
        }

        return response()->json([
            'data' => $this->summary($symbol, $user, $token),
        ]);
    }

    private function userFromRequest(Request $request): ?User
    {
        $bearer = $request->bearerToken();
        if (! $bearer || $bearer === 'null') {
            return null;
        }

        $access = PersonalAccessToken::findToken($bearer);
        if ($access === null) {
            return null;
        }

        if ($access->expires_at !== null && $access->expires_at->isPast()) {
            return null;
        }

        $owner = $access->tokenable;

        return $owner instanceof User ? $owner : null;
    }

    private function summary(string $symbol, ?User $user, mixed $token): array
    {
        $up = CoinPriceVote::query()->where('symbol', $symbol)->where('direction', 'up')->count();
        $down = CoinPriceVote::query()->where('symbol', $symbol)->where('direction', 'down')->count();
        $total = $up + $down;

        $mine = null;
        if ($user) {
            $mine = CoinPriceVote::query()
                ->where('symbol', $symbol)
                ->where('user_id', $user->id)
                ->value('direction');
        } elseif (is_string($token) && $token !== '') {
            $mine = CoinPriceVote::query()
                ->where('symbol', $symbol)
                ->whereNull('user_id')
                ->where('voter_token', $token)
                ->value('direction');
        }

        return [
            'up' => $up,
            'down' => $down,
            'up_percent' => $total ? round($up / $total * 100, 2) : 0,
            'down_percent' => $total ? round($down / $total * 100, 2) : 0,
            'mine' => $mine,
            'voter_token' => is_string($token) ? $token : null,
        ];
    }
}
