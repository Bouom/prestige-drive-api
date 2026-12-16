<?php

namespace App\Http\Controllers\Api\Vtc\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What a client must have before any VTC booking is created (vtc_spec.md
 * §4.5), whichever way the booking is made: a simulation or an accepted
 * mise à disposition quote.
 */
trait ChecksBookingPreconditions
{
    /**
     * Card on file when enforced, then a full postal address (saved on the
     * account). Null when the client may book.
     */
    protected function bookingPreconditionError(Request $request): ?JsonResponse
    {
        $user = $request->user();

        if (config('lcp.vtc.require_card_on_file') && ! $user->paymentMethods()->exists()) {
            return $this->sendError(
                'Vous devez enregistrer une carte bancaire avant de réserver, même pour un paiement en espèces.',
                ['code' => 'card_required'],
                422
            );
        }

        $address = [];
        foreach (['address', 'postal_code', 'city', 'country'] as $field) {
            $value = trim((string) ($request->input($field) ?: $user->{$field}));
            if ($value === '') {
                return $this->sendError(
                    'Veuillez compléter votre adresse (rue, code postal, ville, pays).',
                    ['code' => 'address_required'],
                    422
                );
            }
            $address[$field] = $value;
        }
        $user->update($address);

        return null;
    }
}
