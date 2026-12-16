<?php

namespace App\Http\Controllers\Api;

use App\Models\ActivityEvent;
use App\Models\Payment;
use App\Models\Ride;
use App\Models\RideQuote;
use App\Models\User;
use App\Models\VtcMadRequest;
use App\Models\VtcQuote;
use App\Models\VtcRide;
use App\Support\AdminRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Page visits (sent by the browser only after cookie consent) and the admin
 * views of client / visitor activity (vtc_spec.md §8.3).
 */
class ActivityController extends BaseController
{
    /**
     * @tags Activité
     *
     * @unauthenticated
     */
    public function pageView(Request $request): JsonResponse
    {
        $data = $request->validate([
            'visitor_id' => 'required|uuid',
            'path' => 'required|string|max:500',
            'referrer' => 'nullable|string|max:500',
        ]);

        ActivityEvent::create([
            'user_id' => $request->user('api')?->id,
            'visitor_id' => $data['visitor_id'],
            'type' => 'page_view',
            'path' => $data['path'],
            'payload' => array_filter(['referrer' => $data['referrer'] ?? null]),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 490, ''),
        ]);

        return $this->sendResponse(null, 'OK');
    }

    /**
     * The activity feed, filterable by type, user or visitor.
     *
     * @tags Admin - Activité
     *
     * @authenticated
     */
    public function index(Request $request): JsonResponse
    {
        $events = ActivityEvent::with('user:id,uuid,first_name,last_name,email,phone')
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->when($request->boolean('exclude_page_views'), fn ($q) => $q->where('type', '!=', 'page_view'))
            ->when($request->filled('user'), fn ($q) => $q->whereHas('user', fn ($u) => $u->where('uuid', $request->user)))
            ->when($request->filled('visitor'), fn ($q) => $q->where('visitor_id', $request->visitor))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', $request->date('to')->endOfDay()))
            ->when($request->boolean('anonymous'), fn ($q) => $q->whereNull('user_id'))
            ->latest('id')
            ->paginate($request->input('per_page', 50));

        return response()->json([
            'data' => collect($events->items())->map(fn (ActivityEvent $e) => [
                'id' => $e->id,
                'type' => $e->type,
                'type_label' => ActivityEvent::TYPE_LABELS[$e->type] ?? $e->type,
                'path' => $e->path,
                'payload' => $e->payload,
                'user' => $e->user ? ['id' => $e->user->uuid, 'full_name' => $e->user->full_name, 'email' => $e->user->email, 'phone' => $e->user->phone] : null,
                'visitor_id' => $e->visitor_id,
                'ip_address' => $e->ip_address,
                'created_at' => $e->created_at?->toIso8601String(),
            ]),
            'meta' => ['current_page' => $events->currentPage(), 'last_page' => $events->lastPage(), 'total' => $events->total()],
        ]);
    }

    /**
     * "Compte d'activité": everything about one client (decision Q4).
     *
     * @tags Admin - Activité
     *
     * @authenticated
     */
    public function account(Request $request, string $uuid): JsonResponse
    {
        $user = User::with('userType')->where('uuid', $uuid)->firstOrFail();

        // A staff account is only readable within the staff matrix.
        if ($user->isAdmin() && $user->id !== $request->user()->id
            && ! AdminRoles::canManage($request->user(), AdminRoles::roleOf($user), 'r')) {
            return $this->sendError('Accès non autorisé.', [], 403);
        }

        $last = fn ($query, int $n = 20) => $query->latest()->limit($n)->get();

        return $this->sendResponse([
            'user' => [
                'id' => $user->uuid,
                'full_name' => $user->full_name,
                'email' => $user->email,
                'phone' => $user->phone,
                'type' => $user->userType?->display_name,
                'address' => trim(implode(' ', array_filter([$user->address, $user->postal_code, $user->city, $user->country]))),
                'is_active' => $user->is_active,
                'created_at' => $user->created_at?->toIso8601String(),
                'last_login_at' => $user->last_login_at?->toIso8601String(),
            ],
            'counts' => [
                'logins' => ActivityEvent::where('user_id', $user->id)->where('type', 'login')->count(),
                'page_views' => ActivityEvent::where('user_id', $user->id)->where('type', 'page_view')->count(),
                'lcp_simulations' => RideQuote::where('user_id', $user->id)->count(),
                'lcp_rides' => Ride::where('customer_id', $user->id)->count(),
                'vtc_simulations' => VtcQuote::where('user_id', $user->id)->count(),
                'vtc_rides' => VtcRide::where('customer_id', $user->id)->count(),
                'mad_requests' => VtcMadRequest::where('user_id', $user->id)->count(),
                'payments_total' => round((float) Payment::where('user_id', $user->id)->where('status', 'succeeded')->sum('amount'), 2),
            ],
            'lcp_rides' => $last(Ride::where('customer_id', $user->id), 10)->map(fn ($r) => [
                'reference' => $r->booking_reference, 'status' => $r->status, 'scheduled_at' => $r->scheduled_at?->toIso8601String(),
                'from' => $r->pickup_address, 'to' => $r->dropoff_address, 'price' => (float) $r->final_price,
            ]),
            'vtc_rides' => $last(VtcRide::where('customer_id', $user->id), 10)->map(fn ($r) => [
                'reference' => $r->booking_reference, 'status' => $r->status, 'scheduled_at' => $r->scheduled_at?->toIso8601String(),
                'from' => $r->pickup_address, 'to' => $r->dropoff_address, 'price' => (float) $r->final_price,
            ]),
            'events' => $last(ActivityEvent::where('user_id', $user->id), 50)->map(fn ($e) => [
                'type' => $e->type,
                'type_label' => ActivityEvent::TYPE_LABELS[$e->type] ?? $e->type,
                'path' => $e->path,
                'payload' => $e->payload,
                'ip_address' => $e->ip_address,
                'created_at' => $e->created_at?->toIso8601String(),
            ]),
        ], 'Compte d\'activité.');
    }
}
