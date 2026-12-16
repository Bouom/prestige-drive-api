<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates every VTC route on lcp.vtc.enabled. While the module is off the
 * routes answer exactly like a route that does not exist.
 */
class EnsureVtcEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('lcp.vtc.enabled')) {
            return response()->json([
                'success' => false,
                'message' => 'Route introuvable.',
            ], 404);
        }

        return $next($request);
    }
}
