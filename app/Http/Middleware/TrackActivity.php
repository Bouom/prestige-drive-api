<?php

namespace App\Http\Middleware;

use App\Models\ActivityEvent;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records client / visitor actions after a successful response (vtc_spec.md
 * §8.3) without touching the controllers that handle them. Never fails a
 * request: a tracking error is logged and ignored.
 *
 * The browser sends X-Visitor-Id only once the visitor accepted cookies.
 */
class TrackActivity
{
    /** method + path pattern => event type */
    private const EVENTS = [
        'POST api/auth/login' => 'login',
        'POST api/auth/register' => 'register',
        'POST api/rides/quote' => 'lcp_simulation',
        'POST api/rides' => 'lcp_booking',
        'POST api/vtc/quotes' => 'vtc_simulation',
        'POST api/vtc/rides' => 'vtc_booking',
        'POST api/vtc/mad-requests' => 'mad_request',
        'POST api/contact' => 'contact',
    ];

    /** Request fields worth keeping (no passwords, no card data). */
    private const KEPT_FIELDS = [
        'email', 'guest_email', 'phone', 'contact_name', 'pickup_address', 'dropoff_address', 'start_address',
        'scheduled_at', 'start_at', 'passenger_count', 'payment_channel', 'discount_code',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $type = self::EVENTS[$request->method().' '.$request->path()] ?? null;
        if ($type && $response->isSuccessful()) {
            try {
                $this->record($request, $type);
            } catch (\Throwable $e) {
                Log::warning('Activity tracking failed', ['type' => $type, 'error' => $e->getMessage()]);
            }
        }

        return $response;
    }

    private function record(Request $request, string $type): void
    {
        $user = $request->user('api');
        if (! $user && in_array($type, ['login', 'register'], true) && $request->filled('email')) {
            $user = User::where('email', strtolower(trim((string) $request->email)))->first();
        }

        $visitor = $request->header('X-Visitor-Id');
        $visitor = $visitor && Str::isUuid($visitor) ? $visitor : null;

        ActivityEvent::create([
            'user_id' => $user?->id,
            'visitor_id' => $visitor,
            'type' => $type,
            'path' => '/'.$request->path(),
            'payload' => array_filter($request->only(self::KEPT_FIELDS), fn ($v) => $v !== null && $v !== ''),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 490, ''),
        ]);

        // Visits made before logging in now belong to the account.
        if ($user && $visitor && $type === 'login') {
            ActivityEvent::where('visitor_id', $visitor)->whereNull('user_id')->update(['user_id' => $user->id]);
        }
    }
}
