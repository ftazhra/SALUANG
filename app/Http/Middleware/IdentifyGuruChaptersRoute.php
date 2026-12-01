<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IdentifyGuruChaptersRoute
{
    private const BUILD_MARKER = 'saluang-guru-chapters-route-20261124-c';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $route = $request->route();
        $user = $request->user();

        if ($user?->role === 'guru') {
            $response->headers->set(
                'X-SALUANG-AUTH-USER-ID',
                (string) $user->id
            );
            $response->headers->set('X-SALUANG-CHAPTERS-ROUTE-BUILD', self::BUILD_MARKER);
            $response->headers->set(
                'X-SALUANG-CHAPTERS-ROUTE-ACTION',
                $route?->getActionName() ?? 'unavailable'
            );
        }

        return $response;
    }
}
