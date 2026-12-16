<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\RideQuoteResource;
use App\Http\Resources\RideResource;
use App\Mail\ClientAccountCreatedByAdminMail;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Ride;
use App\Models\RideQuote;
use App\Models\User;
use App\Models\UserType;
use App\Models\VehicleBrand;
use App\Models\VehicleModel;
use App\Services\AuditLogger;
use App\Services\LocationService;
use App\Services\NotificationService;
use App\Services\PricingService;
use App\Services\StripeCustomerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod as StripePaymentMethod;
use Stripe\SetupIntent;
use Stripe\Stripe;

class AdminSimulationController extends BaseController
{
    public function __construct(
        private readonly LocationService $locationService,
        private readonly PricingService $pricingService,
        private readonly NotificationService $notificationService,
        private readonly StripeCustomerService $stripeCustomerService
    ) {
        $sandbox = config('services.stripe.sandbox');
        $apiKey = $sandbox
            ? config('services.stripe.test_secret', config('services.stripe.secret'))
            : config('services.stripe.secret');
        Stripe::setApiKey($apiKey);
    }

    /**
     * Display a listing of all simulations (quotes) in the system.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = RideQuote::query()->with([
            'user',
            'createdByAdmin',
            'tripType',
            'vehicleBrand',
            'vehicleModel',
            'convertedToRide',
        ]);

        // Filter by origin: admin vs client
        if ($request->filled('created_by') && $request->created_by !== 'all') {
            if ($request->created_by === 'admin') {
                $query->whereNotNull('created_by_admin_id');
            } elseif ($request->created_by === 'client') {
                $query->whereNull('created_by_admin_id');
            }
        }

        // Filter by status
        if ($request->filled('status') && $request->status !== 'all') {
            switch ($request->status) {
                case 'valid':
                    $query->whereNull('converted_to_ride_id')
                        ->where('expires_at', '>', now());
                    break;
                case 'converted':
                    $query->whereNotNull('converted_to_ride_id');
                    break;
                case 'expired':
                    $query->whereNull('converted_to_ride_id')
                        ->where('expires_at', '<=', now());
                    break;
            }
        }

        // Search by client or address
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('pickup_address', 'like', "%{$search}%")
                    ->orWhere('dropoff_address', 'like', "%{$search}%")
                    ->orWhere('guest_email', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    })
                    ->orWhereHas('createdByAdmin', function ($aq) use ($search) {
                        $aq->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        // Date range
        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = $request->input('sort_order', 'desc');
        $query->orderBy($sortBy, $sortOrder);

        $quotes = $query->paginate($request->input('per_page', 15));

        return RideQuoteResource::collection($quotes);
    }

    /**
     * Create a simulation for an existing or newly registered client.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'pickup_address' => 'required|string',
            'pickup_latitude' => 'required|numeric',
            'pickup_longitude' => 'required|numeric',
            'dropoff_address' => 'required|string',
            'dropoff_latitude' => 'required|numeric',
            'dropoff_longitude' => 'required|numeric',
            'trip_type_id' => 'nullable|exists:trip_types,id',
            'trip_purpose' => 'nullable|string|in:personal,professional,vulnerable',
            'is_round_trip' => 'nullable|boolean',
            'passenger_count' => 'nullable|integer|min:1|max:8',
            'vehicle_brand_id' => 'nullable|exists:vehicle_brands,id',
            'vehicle_model_id' => 'nullable|exists:vehicle_models,id',
            'vehicle_brand_name' => 'nullable|string',
            'vehicle_model_name' => 'nullable|string',
            'scheduled_at' => 'nullable|date',
            'return_scheduled_at' => 'nullable|date',
            'rate_per_km' => 'nullable|numeric|min:0.01',
            'return_fee' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'discount_authorized_by' => 'nullable|string|max:150',
            'customer_type' => 'nullable|string|in:individual,professional',
            // Client specification
            'user_id' => [
                'nullable',
                function ($attribute, $value, $fail) {
                    if ($value) {
                        $userExists = User::where('id', $value)
                            ->orWhere('uuid', $value)
                            ->exists();
                        if (! $userExists) {
                            $fail('Le client sélectionné est introuvable.');
                        }
                    }
                },
            ],
            'user_uuid' => 'nullable|string|exists:users,uuid',
            'client_email' => 'required_without_all:user_id,user_uuid|nullable|email',
            'client_first_name' => 'required_without_all:user_id,user_uuid|nullable|string|max:100',
            'client_last_name' => 'required_without_all:user_id,user_uuid|nullable|string|max:100',
            'client_phone' => 'nullable|string|max:30',
        ]);

        $accountCreated = false;
        $generatedPassword = null;
        $client = null;
        $adminUser = $request->user();

        // 1. Resolve client
        if ($request->filled('user_id') || $request->filled('user_uuid')) {
            $identifier = $request->user_uuid ?? $request->user_id;
            $client = User::where('id', $identifier)
                ->orWhere('uuid', $identifier)
                ->first();
            if (! $client) {
                return $this->sendError('Client introuvable.', ['user_id' => ['Le client sélectionné est introuvable.']], 422);
            }
        } else {
            $email = strtolower(trim($request->client_email));
            $existingUser = User::where('email', $email)->first();

            if ($existingUser) {
                $client = $existingUser;
            } else {
                // Generate a friendly password: FirstName + random digits (at least 8 chars total)
                $firstName = ucfirst(preg_replace('/[^a-zA-Z0-9]/', '', $request->client_first_name)) ?: 'Client';
                $digitsNeeded = max(4, 8 - strlen($firstName));
                $randomDigits = (string) rand((int) pow(10, $digitsNeeded - 1), (int) (pow(10, $digitsNeeded) - 1));
                $generatedPassword = $firstName.$randomDigits;

                $clientType = UserType::where('name', 'client')->first();

                $client = User::create([
                    'uuid' => (string) Str::uuid(),
                    'user_type_id' => $clientType?->id,
                    'first_name' => trim($request->client_first_name),
                    'last_name' => trim($request->client_last_name),
                    'email' => $email,
                    'phone' => $request->client_phone ? trim($request->client_phone) : null,
                    'password' => Hash::make($generatedPassword),
                    'email_verified_at' => now(), // Automatically verified
                    'is_active' => true,
                    'is_verified' => true,
                ]);

                $accountCreated = true;

                // Send email with credentials and advice to update password
                try {
                    Mail::to($client->email)->send(new ClientAccountCreatedByAdminMail($client, $generatedPassword));
                } catch (\Exception $e) {
                    Log::error('Failed to send client credentials email', [
                        'user_id' => $client->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // 2. Resolve vehicle brand and model
        $vehicleBrandId = $request->vehicle_brand_id;
        if (! $vehicleBrandId && $request->vehicle_brand_name) {
            $brand = VehicleBrand::firstOrCreate(
                ['name' => $request->vehicle_brand_name],
                ['slug' => Str::slug($request->vehicle_brand_name), 'is_active' => true]
            );
            $vehicleBrandId = $brand->id;
        }

        $vehicleModelId = $request->vehicle_model_id;
        if (! $vehicleModelId && $request->vehicle_model_name && $vehicleBrandId) {
            $model = VehicleModel::firstOrCreate(
                ['vehicle_brand_id' => $vehicleBrandId, 'name' => $request->vehicle_model_name],
                ['slug' => Str::slug($request->vehicle_model_name), 'is_active' => true]
            );
            $vehicleModelId = $model->id;
        }

        // 3. Resolve Trip Type (default to active trip type if not explicitly selected)
        $tripTypeId = $request->trip_type_id
            ?: \App\Models\TripType::where('is_active', true)->value('id')
            ?: \App\Models\TripType::value('id')
            ?: 1;

        // 4. Measure route distance & duration
        $route = $this->locationService->routeDistance(
            (float) $request->pickup_latitude,
            (float) $request->pickup_longitude,
            (float) $request->dropoff_latitude,
            (float) $request->dropoff_longitude
        );

        if ($request->boolean('is_round_trip')) {
            $route['distance_km'] = round($route['distance_km'] * 2, 2);
            $route['duration_minutes'] *= 2;
        }

        // 5. Calculate pricing with overrides if specified
        $pricingOptions = [
            'customer_type' => $request->customer_type,
            'custom_rate_per_km' => $request->filled('rate_per_km') ? (float) $request->rate_per_km : null,
            'custom_return_fee' => $request->filled('return_fee') ? (float) $request->return_fee : null,
            'custom_discount_amount' => $request->filled('discount_amount') ? (float) $request->discount_amount : null,
            'discount_authorized_by' => $request->input('discount_authorized_by'),
        ];

        $pricing = $this->pricingService->calculate(
            distanceKm: $route['distance_km'],
            isRoundTrip: $request->boolean('is_round_trip'),
            tripTypeId: $tripTypeId,
            options: $pricingOptions,
            user: $client,
        );

        // 6. Store RideQuote
        $quote = RideQuote::create([
            'user_id' => $client->id,
            'created_by_admin_id' => $adminUser ? $adminUser->id : null,
            'pickup_address' => $request->pickup_address,
            'pickup_latitude' => $request->pickup_latitude,
            'pickup_longitude' => $request->pickup_longitude,
            'dropoff_address' => $request->dropoff_address,
            'dropoff_latitude' => $request->dropoff_latitude,
            'dropoff_longitude' => $request->dropoff_longitude,
            'trip_type_id' => $tripTypeId,
            'trip_purpose' => $request->trip_purpose ?? 'personal',
            'is_round_trip' => $request->boolean('is_round_trip'),
            'passenger_count' => $request->passenger_count ?? 1,
            'vehicle_brand_id' => $vehicleBrandId,
            'vehicle_model_id' => $vehicleModelId,
            'scheduled_at' => $request->scheduled_at,
            'return_scheduled_at' => $request->return_scheduled_at,
            'estimated_distance_km' => $route['distance_km'],
            'estimated_duration_min' => $route['duration_minutes'],
            'estimated_price' => $pricing['final_total'],
            'rate_per_km' => $pricing['base_rate_per_km'],
            'return_fee' => $pricing['return_fee'],
            'discount_amount' => $pricing['total_discounts'] ?? 0,
            'discount_authorized_by' => $request->input('discount_authorized_by'),
            'pricing_breakdown' => $pricing,
            'customer_type' => $request->customer_type ?? 'individual',
            'session_id' => session()->getId(),
            'ip_address' => $request->ip(),
            'expires_at' => now()->addHours(24),
        ]);

        $quote->load(['user', 'createdByAdmin', 'tripType', 'vehicleBrand', 'vehicleModel']);

        // 6. Send simulation notification email to client
        $this->notificationService->sendSimulationCreatedNotification($quote, $pricing);

        return $this->sendResponse([
            'quote' => new RideQuoteResource($quote, $pricing),
            'pricing' => $pricing,
            'client' => [
                'id' => $client->id,
                'uuid' => $client->uuid,
                'first_name' => $client->first_name,
                'last_name' => $client->last_name,
                'full_name' => $client->first_name.' '.$client->last_name,
                'email' => $client->email,
                'phone' => $client->phone,
            ],
            'account_created' => $accountCreated,
            'generated_password' => $generatedPassword,
        ], 'Simulation générée avec succès pour le client.');
    }

    /**
     * Get details of a single simulation.
     */
    public function show(int $id): JsonResponse
    {
        $quote = RideQuote::with([
            'user',
            'tripType',
            'vehicleBrand',
            'vehicleModel',
            'convertedToRide',
        ])->findOrFail($id);

        return $this->sendResponse(
            new RideQuoteResource($quote),
            'Détails de la simulation récupérés.'
        );
    }

    /**
     * Charge a client's card for a simulation and convert it into a confirmed ride.
     */
    public function chargeCard(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'payment_mode' => 'required|in:full,advance,cash_setup',
            'card_token' => 'nullable|string',
            'payment_method_id' => 'nullable|string',
            'card_number' => 'nullable|string',
            'exp_month' => 'nullable|numeric|min:1|max:12',
            'exp_year' => 'nullable|numeric|min:2024|max:2050',
            'cvc' => 'nullable|string|min:3|max:4',
            'cardholder_name' => 'nullable|string|max:150',
        ]);

        $quote = RideQuote::with([
            'user',
            'tripType',
            'vehicleBrand',
            'vehicleModel',
            'convertedToRide',
        ])->findOrFail($id);

        if ($quote->converted_to_ride_id) {
            return $this->sendError('Cette simulation a déjà été transformée en réservation.', [], 422);
        }

        if ($quote->expires_at && $quote->expires_at->isPast()) {
            return $this->sendError('Cette simulation a expiré.', [], 422);
        }

        $client = $quote->user;
        if (! $client) {
            return $this->sendError('Client introuvable pour ce devis.', [], 422);
        }

        $adminUser = $request->user();
        $pricing = $quote->pricing_breakdown ?? [];
        $finalPrice = (float) ($quote->estimated_price ?: ($pricing['final_total'] ?? 0));

        if ($finalPrice <= 0) {
            return $this->sendError('Montant de la simulation invalide.', [], 422);
        }

        $paymentMode = $request->input('payment_mode', 'full');
        $amountToCharge = match ($paymentMode) {
            'full' => $finalPrice,
            'advance' => round($finalPrice / 3, 2),
            'cash_setup' => 0.0,
        };

        DB::beginTransaction();
        try {
            // 1. Resolve Stripe Customer
            $stripeCustomerId = $this->stripeCustomerService->customerIdFor($client);

            // 2. Resolve or Create Stripe PaymentMethod
            $cardholderName = $request->cardholder_name ?: $client->full_name;
            $paymentMethod = null;

            if ($request->filled('payment_method_id')) {
                $paymentMethod = StripePaymentMethod::retrieve($request->payment_method_id);
                if ($paymentMethod->customer !== $stripeCustomerId) {
                    $paymentMethod->attach(['customer' => $stripeCustomerId]);
                }
            } elseif ($request->filled('card_token')) {
                $paymentMethod = StripePaymentMethod::create([
                    'type' => 'card',
                    'card' => ['token' => $request->card_token],
                    'billing_details' => [
                        'name' => $cardholderName,
                        'email' => $client->email,
                    ],
                ]);
                $paymentMethod->attach(['customer' => $stripeCustomerId]);
            } elseif ($request->filled('card_number')) {
                $cleanNumber = preg_replace('/\s+/', '', $request->card_number);
                try {
                    $paymentMethod = StripePaymentMethod::create([
                        'type' => 'card',
                        'card' => [
                            'number' => $cleanNumber,
                            'exp_month' => (int) $request->exp_month,
                            'exp_year' => (int) $request->exp_year,
                            'cvc' => $request->cvc,
                        ],
                        'billing_details' => [
                            'name' => $cardholderName,
                            'email' => $client->email,
                        ],
                    ]);
                    $paymentMethod->attach(['customer' => $stripeCustomerId]);
                } catch (\Exception $stripeEx) {
                    // Fallback in sandbox / test environment if raw card data API is restricted
                    if (config('services.stripe.sandbox') || str_starts_with($cleanNumber, '4242')) {
                        $paymentMethod = StripePaymentMethod::create([
                            'type' => 'card',
                            'card' => ['token' => 'tok_visa'],
                            'billing_details' => [
                                'name' => $cardholderName,
                                'email' => $client->email,
                            ],
                        ]);
                        $paymentMethod->attach(['customer' => $stripeCustomerId]);
                    } else {
                        throw $stripeEx;
                    }
                }
            } else {
                return $this->sendError('Informations de carte bancaire manquantes.', [], 422);
            }

            // Save PaymentMethod locally for client
            PaymentMethod::updateOrCreate(
                [
                    'user_id' => $client->id,
                    'gateway_payment_method_id' => $paymentMethod->id,
                ],
                [
                    'type' => 'card',
                    'brand' => $paymentMethod->card->brand ?? 'visa',
                    'last4' => $paymentMethod->card->last4 ?? '4242',
                    'exp_month' => $paymentMethod->card->exp_month ?? (int) $request->exp_month,
                    'exp_year' => $paymentMethod->card->exp_year ?? (int) $request->exp_year,
                    'is_default' => true,
                ]
            );

            // 3. Process Stripe PaymentIntent or SetupIntent
            $stripePaymentIntentId = null;
            if ($paymentMode === 'cash_setup') {
                $setupIntent = SetupIntent::create([
                    'customer' => $stripeCustomerId,
                    'payment_method' => $paymentMethod->id,
                    'confirm' => true,
                    'usage' => 'off_session',
                    'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
                    'metadata' => [
                        'quote_id' => $quote->id,
                        'user_id' => $client->id,
                        'admin_id' => $adminUser->id,
                    ],
                ]);

                if ($setupIntent->status !== 'succeeded') {
                    throw new \Exception("L'enregistrement de l'empreinte carte a échoué (statut: {$setupIntent->status}).");
                }
            } else {
                $paymentIntent = PaymentIntent::create([
                    'amount' => (int) round($amountToCharge * 100),
                    'currency' => 'eur',
                    'customer' => $stripeCustomerId,
                    'payment_method' => $paymentMethod->id,
                    'confirm' => true,
                    'off_session' => true,
                    'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
                    'description' => "Règlement devis #{$quote->id} par carte (Admin)",
                    'metadata' => [
                        'quote_id' => $quote->id,
                        'user_id' => $client->id,
                        'admin_id' => $adminUser->id,
                        'payment_mode' => $paymentMode,
                    ],
                ]);

                if ($paymentIntent->status !== 'succeeded') {
                    throw new \Exception("Le paiement a échoué auprès de la banque (statut: {$paymentIntent->status}).");
                }
                $stripePaymentIntentId = $paymentIntent->id;
            }

            // 4. Create the Ride (Booking)
            $companyId = $client->isCompany()
                ? $client->companies()->value('companies.id')
                : null;

            $ride = Ride::create([
                'customer_id' => $client->id,
                'company_id' => $companyId,
                'trip_type_id' => $quote->trip_type_id,
                'pickup_address' => $quote->pickup_address,
                'pickup_latitude' => $quote->pickup_latitude,
                'pickup_longitude' => $quote->pickup_longitude,
                'dropoff_address' => $quote->dropoff_address,
                'dropoff_latitude' => $quote->dropoff_latitude,
                'dropoff_longitude' => $quote->dropoff_longitude,
                'estimated_distance_km' => $quote->estimated_distance_km,
                'estimated_duration_min' => $quote->estimated_duration_min,
                'is_round_trip' => $quote->is_round_trip,
                'scheduled_at' => $quote->scheduled_at,
                'return_scheduled_at' => $quote->return_scheduled_at,
                'passenger_count' => $quote->passenger_count,
                'discount_code' => $quote->discount_code,
                'discount_amount' => $quote->discount_amount,
                'base_price' => $pricing['base_price'] ?? 0,
                'return_fee' => $pricing['return_fee'] ?? 0,
                'surcharge' => $pricing['total_surcharges'] ?? 0,
                'total_price' => $pricing['subtotal'] ?? $finalPrice,
                'taxes' => $pricing['tax_amount'] ?? 0,
                'final_price' => $finalPrice,
                'platform_fee' => $pricing['platform_fee_amount'] ?? 0,
                'driver_earnings' => $pricing['driver_earnings'] ?? 0,
                'payment_type' => $paymentMode === 'cash_setup' ? 'none' : $paymentMode,
                'payment_channel' => $paymentMode === 'cash_setup' ? 'cash' : 'card',
                'advance_amount' => $paymentMode === 'advance' ? $amountToCharge : null,
                'amount_paid' => $amountToCharge,
                'status' => 'confirmed',
                'payment_status' => match ($paymentMode) {
                    'full' => 'paid',
                    'advance' => 'authorized',
                    'cash_setup' => 'pending',
                },
                'admin_notes' => "Règlement effectué par carte bancaire par {$adminUser->full_name} le ".now()->format('d/m/Y à H:i'),
            ]);

            // Save pricing snapshot
            $this->pricingService->createSnapshot($ride, $pricing);

            // Mark quote converted
            $quote->update(['converted_to_ride_id' => $ride->id]);

            // 5. Create Payment record if money was charged
            if ($amountToCharge > 0) {
                Payment::create([
                    'payable_type' => Ride::class,
                    'payable_id' => $ride->id,
                    'user_id' => $client->id,
                    'amount' => $amountToCharge,
                    'currency' => 'eur',
                    'status' => 'succeeded',
                    'gateway' => 'stripe',
                    'captured_at' => now(),
                    'metadata' => [
                        'stripe_payment_intent_id' => $stripePaymentIntentId,
                        'card_brand' => $paymentMethod->card->brand ?? 'visa',
                        'card_last4' => $paymentMethod->card->last4 ?? '4242',
                        'charged_by_admin_id' => $adminUser->id,
                        'payment_mode' => $paymentMode,
                    ],
                ]);
            }

            // 6. Audit Logging
            $modeLabel = match ($paymentMode) {
                'full' => "Paiement 100% ({$amountToCharge} €)",
                'advance' => "Acompte 1/3 ({$amountToCharge} €)",
                'cash_setup' => 'Empreinte CB (0 €) pour règlement en espèces',
            };

            AuditLogger::log(
                'payment.admin_card_charge',
                "Encaissement CB ({$modeLabel}) effectué par {$adminUser->full_name} pour la course {$ride->booking_reference} (Client: {$client->full_name})",
                $ride,
                ['payments', 'simulations', 'admin', 'stripe'],
                [
                    'quote_id' => $quote->id,
                    'ride_id' => $ride->id,
                    'ride_uuid' => $ride->uuid,
                    'booking_reference' => $ride->booking_reference,
                    'client_id' => $client->id,
                    'client_name' => $client->full_name,
                    'client_email' => $client->email,
                    'payment_mode' => $paymentMode,
                    'amount_charged' => $amountToCharge,
                    'card_brand' => $paymentMethod->card->brand ?? 'visa',
                    'card_last4' => $paymentMethod->card->last4 ?? '4242',
                ]
            );

            // 7. Notify client that reservation is confirmed
            $this->notificationService->sendRideConfirmationNotification($ride);

            DB::commit();

            return $this->sendResponse([
                'ride' => new RideResource($ride->fresh(['customer', 'tripType'])),
                'quote' => new RideQuoteResource($quote->fresh()),
                'payment' => [
                    'mode' => $paymentMode,
                    'amount_paid' => $amountToCharge,
                    'card_brand' => $paymentMethod->card->brand ?? 'visa',
                    'card_last4' => $paymentMethod->card->last4 ?? '4242',
                ],
            ], "Règlement par carte bancaire validé et course {$ride->booking_reference} confirmée avec succès.");
        } catch (\Stripe\Exception\CardException $e) {
            DB::rollBack();

            return $this->sendError('Carte refusée par la banque : '.$e->getMessage(), [], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Admin charge card failed', [
                'quote_id' => $id,
                'admin_id' => $adminUser->id,
                'error' => $e->getMessage(),
            ]);

            return $this->sendError('Erreur lors du traitement du paiement : '.$e->getMessage(), [], 500);
        }
    }
}
