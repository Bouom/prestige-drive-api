<?php

namespace App\Support;

use App\Models\VtcRide;

/**
 * GPS hand-off for the driver (vtc_spec.md §5.9): the destination is opened
 * prefilled in the app of his choice. There is no in-app tracking; the
 * "Partager mon trajet" helper only prefills an SMS / WhatsApp message.
 */
class VtcNavigationLinks
{
    /**
     * @return array{pickup: array<string, string>, dropoff: array<string, string>, share: array{sms: string, whatsapp: string}}
     */
    public static function for(VtcRide $ride): array
    {
        $text = rawurlencode("Course {$ride->booking_reference} en cours vers {$ride->dropoff_address}. Suivi de mon trajet : ");

        return [
            'pickup' => self::to((float) $ride->pickup_latitude, (float) $ride->pickup_longitude, (string) $ride->pickup_address),
            'dropoff' => self::to((float) $ride->dropoff_latitude, (float) $ride->dropoff_longitude, (string) $ride->dropoff_address),
            'share' => [
                'sms' => "sms:?&body={$text}",
                'whatsapp' => "https://wa.me/?text={$text}",
            ],
        ];
    }

    /**
     * @return array{waze: string, google_maps: string, apple_maps: string, mappy: string}
     */
    private static function to(float $lat, float $lng, string $address): array
    {
        return [
            'waze' => "https://waze.com/ul?ll={$lat},{$lng}&navigate=yes",
            'google_maps' => "https://www.google.com/maps/dir/?api=1&destination={$lat},{$lng}&travelmode=driving",
            'apple_maps' => "https://maps.apple.com/?daddr={$lat},{$lng}&dirflg=d",
            'mappy' => 'https://fr.mappy.com/plan#/'.rawurlencode($address),
        ];
    }
}
