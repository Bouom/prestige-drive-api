<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityEvent extends Model
{
    const UPDATED_AT = null;

    public const TYPE_LABELS = [
        'page_view' => 'Visite de page',
        'login' => 'Connexion',
        'register' => 'Inscription',
        'lcp_simulation' => 'Simulation (location de chauffeur)',
        'lcp_booking' => 'Réservation (location de chauffeur)',
        'vtc_simulation' => 'Simulation VTC',
        'vtc_booking' => 'Réservation VTC',
        'mad_request' => 'Demande de mise à disposition',
        'contact' => 'Message de contact',
    ];

    protected $fillable = ['user_id', 'visitor_id', 'type', 'path', 'payload', 'ip_address', 'user_agent'];

    protected $casts = ['payload' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
