<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BaseController extends Controller
{
    /**
     * Which dashboard space a listing should be scoped to.
     *
     * One person can hold several capacities at once — a chauffeur is also a
     * client of the platform, and an admin may be either. Scoping a list by
     * *who the user is* therefore gives the wrong answer: browsing "Espace
     * Client", a chauffeur must see the rides he booked, not the ones he
     * drove. The caller states the space with `?as=client|driver|company`.
     *
     * Without the parameter the historical behaviour is kept — infer from
     * the user's type — so existing callers are unaffected.
     *
     * `as` never widens access: every space is checked against a capacity
     * the user actually holds.
     *
     * @return 'admin'|'driver'|'company'|'client'
     *
     * @throws ValidationException when the user has no such capacity
     */
    protected function resolveSpace(Request $request, User $user): string
    {
        $requested = $request->input('as');

        if ($requested === null) {
            return match (true) {
                $user->isAdmin() => 'admin',
                $user->isDriver() && $user->driverProfile !== null => 'driver',
                $user->isCompany() && $user->companies()->exists() => 'company',
                default => 'client',
            };
        }

        if (! in_array($requested, ['client', 'driver', 'company'], true)) {
            throw ValidationException::withMessages([
                'as' => 'Espace invalide.',
            ]);
        }

        if ($requested === 'driver' && $user->driverProfile === null && ! $user->isAdmin()) {
            throw ValidationException::withMessages([
                'as' => "Vous n'avez pas de compte chauffeur.",
            ]);
        }

        if ($requested === 'company' && ! $user->companies()->exists() && ! $user->isAdmin()) {
            throw ValidationException::withMessages([
                'as' => "Vous n'êtes rattaché à aucune société.",
            ]);
        }

        return $requested;
    }

    /**
     * Success response method.
     */
    public function sendResponse(mixed $result, string $message): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $result,
            'message' => $message,
        ], 200);
    }

    /**
     * Return error response.
     *
     * @param  array<string, mixed>  $errorMessages
     */
    public function sendError(string $error, array $errorMessages = [], int $code = 404): JsonResponse
    {
        $response = [
            'success' => false,
            'message' => $error,
        ];

        if (! empty($errorMessages)) {
            $response['data'] = $errorMessages;
        }

        return response()->json($response, $code);
    }
}
