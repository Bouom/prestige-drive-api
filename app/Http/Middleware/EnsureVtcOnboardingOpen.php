<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Provider enrolment is open when the VTC service is, or ahead of it when
 * lcp.vtc.provider_onboarding_open is on.
 */
class EnsureVtcOnboardingOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('lcp.vtc.enabled') && ! config('lcp.vtc.provider_onboarding_open')) {
            return response()->json([
                'success' => false,
                'message' => 'Route introuvable.',
            ], 404);
        }

        return $next($request);
    }
}
