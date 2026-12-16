<?php

namespace App\Services;

use App\Mail\AdminEventMail;
use App\Mail\CompanyRejectedMail;
use App\Mail\CompanyVerifiedMail;
use App\Mail\ComplianceNoticeMail;
use App\Mail\DocumentExpiringMail;
use App\Mail\DriverCreatedByCompanyMail;
use App\Mail\DriverRejectedMail;
use App\Mail\DriverVerifiedMail;
use App\Mail\PasswordResetMail;
use App\Mail\PaymentReceiptMail;
use App\Mail\RefundProcessedMail;
use App\Mail\RideAssignedMail;
use App\Mail\RideAvailableMail;
use App\Mail\RideCancelledMail;
use App\Mail\RideCompletedMail;
use App\Mail\RideConfirmationMail;
use App\Mail\RideDirectPaymentMail;
use App\Mail\SimulationCreatedMail;
use App\Mail\ViolationForwardedMail;
use App\Mail\VtcNoticeMail;
use App\Mail\VtcRideMail;
use App\Mail\WelcomeMail;
use App\Models\Company;
use App\Models\Document;
use App\Models\DriverProfile;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Ride;
use App\Models\RideQuote;
use App\Models\User;
use App\Models\Violation;
use App\Models\VtcRide;
use App\Notifications\ReviewReceivedNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class NotificationService
{
    /**
     * Send welcome notification to new user.
     */
    public function sendWelcomeNotification(User $user): void
    {
        try {
            // Send email
            Mail::to($user->email)->send(new WelcomeMail($user));

            // Create in-app notification
            $this->createNotification($user, [
                'type' => 'welcome',
                'title' => 'Bienvenue sur LCP VTC',
                'message' => 'Votre compte a été créé avec succès',
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send welcome notification', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send the client a recap of a ride simulation, by email.
     *
     * Fires for both a first quote and a re-simulation. Guest quotes (no
     * account, only a `guest_email`) get the email but no in-app
     * notification, since `createNotification()` needs a real User.
     */
    public function sendSimulationCreatedNotification(RideQuote $quote, array $pricing): void
    {
        $recipient = $quote->user?->email ?? $quote->guest_email;

        if (! $recipient) {
            return;
        }

        try {
            Mail::to($recipient)->send(new SimulationCreatedMail($quote, $pricing));

            if ($quote->user) {
                $this->createNotification($quote->user, [
                    'type' => 'ride_simulation',
                    'title' => 'Simulation de course',
                    'message' => "Votre simulation {$quote->pickup_address} → {$quote->dropoff_address} est prête",
                    'data' => ['quote_id' => $quote->id, 'estimated_price' => $pricing['final_total']],
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to send simulation created notification', [
                'quote_id' => $quote->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send password reset notification.
     */
    public function sendPasswordResetNotification(User $user, string $token): void
    {
        try {
            Mail::to($user->email)->send(new PasswordResetMail($user, $token));

            $this->createNotification($user, [
                'type' => 'password_reset',
                'title' => 'Réinitialisation de mot de passe',
                'message' => 'Un lien de réinitialisation a été envoyé à votre email',
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send password reset notification', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send ride confirmation notification.
     */
    public function sendRideConfirmationNotification(Ride $ride): void
    {
        try {
            Mail::to($ride->customer->email)->send(new RideConfirmationMail($ride));

            $this->createNotification($ride->customer, [
                'type' => 'ride_confirmed',
                'title' => 'Réservation confirmée',
                'message' => "Votre course #{$ride->uuid} a été confirmée",
                'data' => ['ride_id' => $ride->id, 'ride_uuid' => $ride->uuid],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send ride confirmation notification', [
                'ride_id' => $ride->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send driver assigned notification (to both customer and driver).
     */
    public function sendDriverAssignedNotification(Ride $ride): void
    {
        try {
            // Notify customer
            Mail::to($ride->customer->email)->send(new RideAssignedMail($ride, 'passenger'));

            $this->createNotification($ride->customer, [
                'type' => 'driver_assigned',
                'title' => 'Chauffeur assigné',
                'message' => "Un chauffeur a été assigné à votre course #{$ride->uuid}",
                'data' => ['ride_id' => $ride->id, 'ride_uuid' => $ride->uuid],
            ]);

            // Notify driver
            if ($ride->driver) {
                Mail::to($ride->driver->user->email)->send(new RideAssignedMail($ride, 'driver'));

                $this->createNotification($ride->driver->user, [
                    'type' => 'ride_assigned',
                    'title' => 'Nouvelle course',
                    'message' => "Une course vous a été assignée #{$ride->uuid}",
                    'data' => ['ride_id' => $ride->id, 'ride_uuid' => $ride->uuid],
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to send driver assigned notification', [
                'ride_id' => $ride->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Broadcast to all active, verified drivers that a confirmed ride is available to claim.
     */
    public function notifyActiveDriversRideAvailable(Ride $ride, ?string $customMessage = null, ?int $excludeDriverUserId = null): void
    {
        try {
            // Blocked drivers (expired document, admin block) cannot claim: do not tempt them.
            $drivers = DriverProfile::where('is_verified', true)
                ->operational()
                ->whereHas('user', function ($q) use ($excludeDriverUserId) {
                    $q->where('is_active', true);
                    if ($excludeDriverUserId) {
                        $q->where('id', '!=', $excludeDriverUserId);
                    }
                })
                ->with('user')
                ->get();

            $dateStr = $ride->scheduled_at ? $ride->scheduled_at->format('d/m/Y à H:i') : 'Immédiatement';

            foreach ($drivers as $driverProfile) {
                $driverUser = $driverProfile->user;
                if (! $driverUser || ! $driverUser->email) {
                    continue;
                }

                // Send email
                Mail::to($driverUser->email)->send(new RideAvailableMail($ride, $driverUser, $customMessage));

                // Send in-app notification
                $this->createNotification($driverUser, [
                    'type' => 'ride_available',
                    'title' => 'Course disponible',
                    'message' => "Nouvelle course disponible : {$ride->pickup_address} → {$ride->dropoff_address} ({$dateStr})",
                    'data' => [
                        'ride_id' => $ride->id,
                        'ride_uuid' => $ride->uuid,
                        'scheduled_at' => $ride->scheduled_at?->toIso8601String(),
                        'pickup_address' => $ride->pickup_address,
                        'dropoff_address' => $ride->dropoff_address,
                    ],
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to broadcast ride available notification to drivers', [
                'ride_id' => $ride->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Tell the driver the client will pay him directly, in cash or by
     * cheque, so he knows to collect the fare and declare it afterwards.
     */
    public function sendDirectPaymentNotification(Ride $ride): void
    {
        try {
            if (! $ride->driver) {
                return;
            }

            $label = $ride->payment_channel === 'cheque' ? 'par chèque' : 'en espèces';

            Mail::to($ride->driver->user->email)->send(new RideDirectPaymentMail($ride));

            $this->createNotification($ride->driver->user, [
                'type' => 'direct_payment_expected',
                'title' => 'Paiement à percevoir',
                'message' => "Le client réglera la course #{$ride->booking_reference} {$label} : ".
                    number_format((float) $ride->final_price, 2).' €',
                'data' => ['ride_id' => $ride->id, 'ride_uuid' => $ride->uuid],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send direct payment notification', [
                'ride_id' => $ride->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send ride completed notification.
     */
    public function sendRideCompletedNotification(Ride $ride): void
    {
        try {
            Mail::to($ride->customer->email)->send(new RideCompletedMail($ride));

            $this->createNotification($ride->customer, [
                'type' => 'ride_completed',
                'title' => 'Course terminée',
                'message' => "Votre course #{$ride->uuid} est terminée",
                'data' => ['ride_id' => $ride->id, 'ride_uuid' => $ride->uuid],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send ride completed notification', [
                'ride_id' => $ride->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send ride cancelled notification.
     */
    public function sendRideCancelledNotification(Ride $ride): void
    {
        try {
            Mail::to($ride->customer->email)->send(new RideCancelledMail($ride));

            $this->createNotification($ride->customer, [
                'type' => 'ride_cancelled',
                'title' => 'Course annulée',
                'message' => "Votre course #{$ride->uuid} a été annulée",
                'data' => ['ride_id' => $ride->id, 'ride_uuid' => $ride->uuid],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send ride cancelled notification', [
                'ride_id' => $ride->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send driver verified notification.
     */
    public function sendDriverVerifiedNotification(User $driver): void
    {
        try {
            Mail::to($driver->email)->send(new DriverVerifiedMail($driver));

            $this->createNotification($driver, [
                'type' => 'driver_verified',
                'title' => 'Compte vérifié',
                'message' => 'Votre compte chauffeur a été vérifié et activé',
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send driver verified notification', [
                'user_id' => $driver->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send driver rejected notification, with the admin-supplied reason.
     */
    public function sendDriverRejectedNotification(User $driver, string $reason): void
    {
        try {
            Mail::to($driver->email)->send(new DriverRejectedMail($driver, $reason));

            $this->createNotification($driver, [
                'type' => 'driver_rejected',
                'title' => 'Compte chauffeur refusé',
                'message' => $reason,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send driver rejected notification', [
                'user_id' => $driver->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send the temporary login password to a driver created by a company.
     */
    public function sendDriverCreatedByCompanyNotification(User $driver, Company $company, string $password): void
    {
        try {
            Mail::to($driver->email)->send(new DriverCreatedByCompanyMail($driver, $company, $password));

            $this->createNotification($driver, [
                'type' => 'driver_account_created',
                'title' => 'Compte chauffeur créé',
                'message' => "Votre compte a été créé par {$company->legal_name}. Consultez votre email pour vos identifiants.",
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send driver created by company notification', [
                'user_id' => $driver->id,
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send company verified notification.
     */
    public function sendCompanyVerifiedNotification(Company $company): void
    {
        try {
            Mail::to($company->email)->send(new CompanyVerifiedMail($company));

            // Get company owner/admin to notify
            $owner = $company->users()->wherePivot('role', 'admin')->first();

            if ($owner) {
                $this->createNotification($owner, [
                    'type' => 'company_verified',
                    'title' => 'Société vérifiée',
                    'message' => "Votre société {$company->legal_name} a été vérifiée",
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to send company verified notification', [
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send company rejected notification, with the admin-supplied reason.
     */
    public function sendCompanyRejectedNotification(Company $company, string $reason): void
    {
        try {
            Mail::to($company->email)->send(new CompanyRejectedMail($company, $reason));

            $owner = $company->users()->wherePivot('role', 'admin')->first();

            if ($owner) {
                $this->createNotification($owner, [
                    'type' => 'company_rejected',
                    'title' => 'Compte société refusé',
                    'message' => $reason,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to send company rejected notification', [
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send payment receipt notification.
     */
    public function sendPaymentReceiptNotification(Payment $payment): void
    {
        try {
            Mail::to($payment->user->email)->send(new PaymentReceiptMail($payment));

            $this->createNotification($payment->user, [
                'type' => 'payment_receipt',
                'title' => 'Reçu de paiement',
                'message' => "Votre paiement de {$payment->amount}€ a été confirmé",
                'data' => ['payment_id' => $payment->id, 'amount' => $payment->amount],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send payment receipt notification', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send refund processed notification.
     */
    public function sendRefundProcessedNotification(Refund $refund): void
    {
        try {
            $user = $refund->payment->user;

            Mail::to($user->email)->send(new RefundProcessedMail($refund));

            $this->createNotification($user, [
                'type' => 'refund_processed',
                'title' => 'Remboursement effectué',
                'message' => "Un remboursement de {$refund->amount}€ a été traité",
                'data' => ['refund_id' => $refund->id, 'amount' => $refund->amount],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send refund processed notification', [
                'refund_id' => $refund->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send document expiring notification.
     */
    public function sendDocumentExpiringNotification(Document $document): void
    {
        try {
            $user = $document->documentable;

            if ($user instanceof User) {
                Mail::to($user->email)->send(new DocumentExpiringMail($document, $user));

                $this->createNotification($user, [
                    'type' => 'document_expiring',
                    'title' => 'Document bientôt expiré',
                    'message' => "Votre {$document->documentType->name} expire le {$document->expires_at->format('d/m/Y')}",
                    'data' => ['document_id' => $document->id],
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to send document expiring notification', [
                'document_id' => $document->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Tell the driver about a PV, once an admin has checked it against the
     * ride. Never called before that check — a client's PV goes to the
     * admin first, by design.
     */
    public function sendViolationForwardedNotification(Violation $violation): void
    {
        try {
            if (! $violation->driver?->user) {
                return;
            }

            $driver = $violation->driver->user;

            Mail::to($driver->email)->send(new ViolationForwardedMail($violation));

            $this->createNotification($driver, [
                'type' => 'violation_forwarded',
                'title' => 'PV reçu pour une de vos courses',
                'message' => 'Un PV de '.number_format((float) $violation->fine_amount, 2).
                    ' € vous a été transmis pour la course #'.($violation->ride?->booking_reference ?? ''),
                'data' => ['violation_uuid' => $violation->uuid, 'ride_uuid' => $violation->ride?->uuid],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send violation forwarded notification', [
                'violation_id' => $violation->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send review received notification.
     */
    public function sendReviewReceivedNotification(User $reviewedUser, $review): void
    {
        try {
            $reviewedUser->notify(new ReviewReceivedNotification($review));

            $this->createNotification($reviewedUser, [
                'type' => 'review_received',
                'title' => 'Nouvel avis reçu',
                'message' => 'Vous avez reçu un nouvel avis',
                'data' => ['review_id' => $review->id],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send review received notification', [
                'user_id' => $reviewedUser->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Notify the platform administrator of a noteworthy event (new simulation,
     * booking, payment, cancellation request, etc). Emails the configured admin
     * address (or falls back to the first admin user), and creates an in-app
     * notification when the recipient matches an actual admin account.
     *
     * @param  array<string, string>  $details  Ordered label => value pairs (event type, client, ride info, ...)
     */
    // ------------------------------------------------------------------
    // VTC module
    // ------------------------------------------------------------------

    /**
     * Booking is firm (cash booked, or card paid): client confirmation + admin alert.
     */
    public function sendVtcBookingConfirmed(VtcRide $ride): void
    {
        $ride->loadMissing(['customer', 'category']);
        $detailsHours = (int) config('lcp.vtc.details_hours_before', 24);

        $this->sendVtcMail($ride, 'booking_confirmed', 'client', [
            'type' => 'vtc_booking_confirmed',
            'title' => 'Réservation VTC prise en compte',
            'message' => "Votre course {$ride->booking_reference} est prise en compte. Vous recevrez les coordonnées de votre chauffeur {$detailsHours} h avant la prise en charge.",
        ]);

        $this->notifyAdmin('vtc_booking', 'Nouvelle réservation VTC', [
            'Référence' => $ride->booking_reference,
            'Client' => $ride->customer->full_name.' ('.$ride->customer->email.')',
            'Type' => $ride->ride_type === 'immediate' ? 'Immédiate' : 'Plus tard',
            'Catégorie' => $ride->category?->name,
            'Départ' => $ride->pickup_address,
            'Arrivée' => $ride->dropoff_address,
            'Date' => $ride->scheduled_at->format('d/m/Y à H:i'),
            'Prix TTC' => number_format((float) $ride->final_price, 2, ',', ' ').' €',
            'Paiement' => $ride->payment_channel === 'cash' ? 'Espèces' : 'Carte',
        ]);
    }

    /**
     * Driver and client get each other's contact details (T-24 h, or at
     * assignment when that is later).
     */
    public function sendVtcContactDetails(VtcRide $ride): void
    {
        $ride->loadMissing(['customer', 'driver.user']);

        $this->sendVtcMail($ride, 'driver_details', 'client', [
            'type' => 'vtc_driver_details',
            'title' => 'Votre chauffeur VTC',
            'message' => "Les coordonnées de votre chauffeur pour la course {$ride->booking_reference} sont disponibles.",
        ]);

        $this->sendVtcMail($ride, 'client_details', 'driver', [
            'type' => 'vtc_client_details',
            'title' => 'Coordonnées du client',
            'message' => "Les coordonnées du client pour la course {$ride->booking_reference} sont disponibles.",
        ]);
    }

    /**
     * A driver took (or was given) the ride outside the details window:
     * ride details to the driver, a short notice to the client. Contacts
     * follow at T-24 h (sendVtcContactDetails).
     */
    public function sendVtcDriverAssigned(VtcRide $ride): void
    {
        $ride->loadMissing(['customer', 'driver.user']);

        $this->sendVtcMail($ride, 'assignment', 'driver', [
            'type' => 'vtc_ride_assigned',
            'title' => 'Course VTC attribuée',
            'message' => "La course {$ride->booking_reference} du {$ride->scheduled_at->format('d/m/Y à H:i')} vous est attribuée.",
        ]);

        if ($ride->customer) {
            $this->createNotification($ride->customer, [
                'type' => 'vtc_driver_found',
                'title' => 'Chauffeur trouvé',
                'message' => "Un chauffeur a été attribué à votre course {$ride->booking_reference}. Ses coordonnées vous seront envoyées 24 h avant la prise en charge.",
                'data' => ['vtc_ride_uuid' => $ride->uuid],
            ]);
        }
    }

    /**
     * In-app only notice about a VTC ride (driver en route, arrived, started…).
     */
    public function sendVtcInApp(User $user, string $title, string $message, VtcRide $ride): void
    {
        $this->createNotification($user, [
            'type' => 'vtc_ride_update',
            'title' => $title,
            'message' => $message,
            'data' => ['vtc_ride_uuid' => $ride->uuid],
        ]);
    }

    /**
     * T-12 h reminder to both parties.
     */
    public function sendVtcReminder(VtcRide $ride): void
    {
        $ride->loadMissing(['customer', 'driver.user']);

        foreach (['client', 'driver'] as $recipient) {
            $this->sendVtcMail($ride, 'reminder', $recipient, [
                'type' => 'vtc_reminder',
                'title' => 'Rappel de course VTC',
                'message' => "Rappel : course {$ride->booking_reference} le {$ride->scheduled_at->format('d/m/Y à H:i')}.",
            ]);
        }
    }

    public function sendVtcCancelled(VtcRide $ride): void
    {
        $ride->loadMissing(['customer', 'driver.user']);

        $this->sendVtcMail($ride, 'cancelled', 'client', [
            'type' => 'vtc_cancelled',
            'title' => 'Course VTC annulée',
            'message' => "Votre course {$ride->booking_reference} a été annulée.",
        ]);

        // An assigned driver only needs the in-app notice.
        if ($ride->driver?->user) {
            $this->createNotification($ride->driver->user, [
                'type' => 'vtc_cancelled',
                'title' => 'Course VTC annulée',
                'message' => "La course {$ride->booking_reference} du {$ride->scheduled_at->format('d/m/Y à H:i')} a été annulée.",
                'data' => ['vtc_ride_uuid' => $ride->uuid],
            ]);
        }
    }

    /**
     * Document compliance notice (expiry warning, automatic block / unblock).
     */
    public function sendComplianceNotice(User $user, string $title, string $message): void
    {
        try {
            Mail::to($user->email)->send(new ComplianceNoticeMail($title, $message, $user->first_name));

            $this->createNotification($user, [
                'type' => 'document_compliance',
                'title' => $title,
                'message' => $message,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send compliance notice', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Mise à disposition quote (or refusal) to the requester — who may have
     * no account, so it goes to the e-mail on the request.
     */
    public function sendVtcMadNotice(\App\Models\VtcMadRequest $request, string $title, string $message): void
    {
        try {
            Mail::to($request->email)->send(new VtcNoticeMail(
                $title,
                $message,
                $request->contact_name,
                '/vtc/mise-a-disposition/'.$request->uuid,
                'Voir ma demande',
            ));

            if ($request->user) {
                $this->createNotification($request->user, [
                    'type' => 'vtc_mad',
                    'title' => $title,
                    'message' => $message,
                    'action_url' => '/vtc/mise-a-disposition/'.$request->uuid,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to send MAD notice', ['mad_request_id' => $request->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Account notice to a VTC provider: email + in-app.
     */
    public function sendVtcProviderNotice(User $user, string $title, string $message): void
    {
        try {
            Mail::to($user->email)->send(new VtcNoticeMail($title, $message, $user->first_name));

            $this->createNotification($user, [
                'type' => 'vtc_provider_notice',
                'title' => $title,
                'message' => $message,
                'action_url' => '/mon-compte/vtc/prestataire',
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send VTC provider notice', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Email and notify every active Administrator (role A, including legacy
     * admins without a role), not just the configured admin address.
     */
    public function notifyAdministrators(string $eventType, string $title, array $details = [], ?string $actionUrl = null): void
    {
        try {
            $administrators = User::whereHas('userType', fn ($q) => $q->where('is_admin', true))
                ->where('is_active', true)
                ->get()
                ->filter(fn (User $u) => \App\Support\AdminRoles::roleOf($u) === 'admin');

            foreach ($administrators as $administrator) {
                Mail::to($administrator->email)->send(new AdminEventMail($eventType, $title, $details, $actionUrl));

                $this->createNotification($administrator, [
                    'type' => $eventType,
                    'title' => $title,
                    'message' => collect($details)->map(fn ($value, $label) => "{$label}: {$value}")->implode(' · '),
                    'data' => $details,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to notify administrators', ['event_type' => $eventType, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param  'client'|'driver'  $recipient
     */
    private function sendVtcMail(VtcRide $ride, string $kind, string $recipient, array $notification): void
    {
        $user = $recipient === 'driver' ? $ride->driver?->user : $ride->customer;
        if (! $user) {
            return;
        }

        try {
            Mail::to($user->email)->send(new VtcRideMail($ride, $kind, $recipient));

            $this->createNotification($user, array_merge($notification, [
                'data' => ['vtc_ride_uuid' => $ride->uuid, 'booking_reference' => $ride->booking_reference],
            ]));
        } catch (\Exception $e) {
            Log::error('Failed to send VTC ride notification', [
                'vtc_ride_id' => $ride->id,
                'kind' => $kind,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function notifyAdmin(string $eventType, string $title, array $details = [], ?string $actionUrl = null): void
    {
        try {
            $configuredEmail = config('lcp.notifications.admin_email');
            $adminUser = $configuredEmail
                ? User::where('email', $configuredEmail)->first()
                : User::whereHas('userType', fn ($q) => $q->where('is_admin', true))->first();

            $recipientEmail = $configuredEmail ?: $adminUser?->email;

            if (! $recipientEmail) {
                return;
            }

            Mail::to($recipientEmail)->send(new AdminEventMail($eventType, $title, $details, $actionUrl));

            if ($adminUser) {
                $this->createNotification($adminUser, [
                    'type' => $eventType,
                    'title' => $title,
                    'message' => collect($details)->map(fn ($value, $label) => "{$label}: {$value}")->implode(' · '),
                    'data' => $details,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to send admin event notification', [
                'event_type' => $eventType,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Create in-app notification record.
     *
     * The `notifications` table follows Laravel's own layout — a char(36)
     * primary key and a single `data` JSON column — so the primary key is
     * generated here and the human-readable text travels inside `data`
     * alongside the event payload. NotificationResource unpacks it again.
     */
    private function createNotification(User $user, array $data): void
    {
        Notification::create([
            'id' => (string) Str::uuid(),
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'type' => $data['type'] ?? 'general',
            'data' => array_merge($data['data'] ?? [], [
                'title' => $data['title'],
                'message' => $data['message'],
                'action_url' => $data['action_url'] ?? null,
            ]),
        ]);
    }
}
