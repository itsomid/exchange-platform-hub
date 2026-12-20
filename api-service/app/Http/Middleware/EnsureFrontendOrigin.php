<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only our own frontend reach the login and registration endpoints.
 *
 * Browsers set the Origin header themselves, so another site's page cannot fake it.
 * A server can: block such a server by IP at the edge as well.
 */
class EnsureFrontendOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (App::isProduction() && ! in_array($request->header('Origin'), config('cors.allowed_origins'), true)) {
            return response()->json(['message' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
