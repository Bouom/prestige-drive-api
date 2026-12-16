<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Company\StoreCompanyDriverRequest;
use App\Http\Requests\Company\StoreCompanyRequest;
use App\Http\Requests\Company\UpdateCompanyRequest;
use App\Http\Resources\CompanyResource;
use App\Http\Resources\DriverProfileResource;
use App\Models\Company;
use App\Models\DriverProfile;
use App\Models\User;
use App\Models\UserType;
use App\Services\DocumentComplianceService;
use App\Services\FileStorageService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CompanyController extends BaseController
{
    public function __construct(
        private NotificationService $notificationService,
    ) {}

    /**
     * Display a listing of companies.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Company::class);

        $companies = Company::query()
            ->when($request->search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('legal_name', 'like', "%{$search}%")
                        ->orWhere('trade_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('registration_number', 'like', "%{$search}%");
                });
            })
            ->when($request->status, function ($query, $status) {
                if ($status === 'active') {
                    $query->where('is_active', true);
                } elseif ($status === 'inactive') {
                    $query->where('is_active', false);
                }
            })
            ->orderBy('created_at', 'desc')
            ->paginate(15);

        return CompanyResource::collection($companies);
    }

    /**
     * Display the specified company.
     */
    public function show(string $uuid): CompanyResource
    {
        $company = Company::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $company);

        return new CompanyResource($company->load(['drivers.user', 'vehicles']));
    }

    /**
     * Store a newly created company.
     */
    public function store(StoreCompanyRequest $request): JsonResponse
    {
        $this->authorize('create', Company::class);

        DB::beginTransaction();
        try {
            $company = Company::create($request->validated());

            DB::commit();

            return $this->sendResponse(
                new CompanyResource($company),
                'Société créée avec succès.'
            );
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->sendError('Échec de la création de la société.', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Update the specified company.
     */
    public function update(UpdateCompanyRequest $request, string $uuid): JsonResponse
    {
        $company = Company::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $company);

        DB::beginTransaction();
        try {
            $company->update($request->validated());
            DB::commit();

            return $this->sendResponse(
                new CompanyResource($company),
                'Société mise à jour avec succès.'
            );
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->sendError('Échec de la mise à jour de la société.', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Remove the specified company.
     */
    public function destroy(string $uuid): JsonResponse
    {
        $company = Company::where('uuid', $uuid)->firstOrFail();
        $this->authorize('delete', $company);

        DB::beginTransaction();
        try {
            $company->delete();
            DB::commit();

            return $this->sendResponse([], 'Société supprimée avec succès.');
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->sendError('Échec de la suppression de la société.', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Upload company documents (KBIS, insurance, etc.).
     */
    public function uploadDocument(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'document_type_id' => 'required|integer|exists:document_types,id',
            'document' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'issued_at' => 'sometimes|nullable|date',
            'expires_at' => 'sometimes|nullable|date',
            'document_number' => 'sometimes|nullable|string|max:100',
        ]);

        $company = Company::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $company);

        $fileStorageService = app(FileStorageService::class);

        $document = $fileStorageService->uploadDocument(
            $request->file('document'),
            $company,
            $request->integer('document_type_id'),
            [
                'issued_at' => $request->input('issued_at'),
                'expires_at' => $request->input('expires_at'),
                'document_number' => $request->input('document_number'),
            ]
        );

        // A valid document lifts an automatic expiry block straight away.
        app(DocumentComplianceService::class)->evaluate($company->fresh());

        return $this->sendResponse(
            [
                'document' => $document,
                'company' => new CompanyResource($company),
            ],
            'Document téléchargé avec succès.'
        );
    }

    /**
     * Create a driver account under this company.
     *
     * Mirrors driver self-registration (minus bank details, documents and password —
     * a temporary password is generated and emailed to the driver). Companies added
     * drivers are assumed pre-approved, so they're marked verified immediately.
     * A company cannot create more drivers than it declared at registration.
     */
    public function storeDriver(StoreCompanyDriverRequest $request, string $uuid): JsonResponse
    {
        $company = Company::where('uuid', $uuid)->firstOrFail();
        $this->authorize('manageUsers', $company);

        if (! $company->is_verified) {
            return $this->sendError(
                'Votre société doit être approuvée par un administrateur avant de pouvoir ajouter des chauffeurs.',
                [],
                403
            );
        }

        if ($company->driverProfiles()->count() >= $company->total_drivers) {
            return $this->sendError(
                "Le nombre maximum de chauffeurs déclarés ({$company->total_drivers}) a été atteint.",
                [],
                422
            );
        }

        $driverUserType = UserType::where('name', 'driver')->firstOrFail();
        $password = Str::password(12);

        $driverProfile = DB::transaction(function () use ($request, $company, $driverUserType, $password) {
            $user = User::create([
                'user_type_id' => $driverUserType->id,
                'first_name' => $request->first_name,
                'last_name' => $request->last_name,
                'email' => $request->email,
                'phone' => $request->phone,
                'password' => $password,
                'date_of_birth' => $request->date_of_birth,
                'gender' => $request->gender,
                'address' => $request->address,
                'postal_code' => $request->postal_code,
                'city' => $request->city,
                'email_verified_at' => now(),
                'is_verified' => true,
            ]);

            $driver = DriverProfile::create([
                'user_id' => $user->id,
                'company_id' => $company->id,
                'license_type_id' => $request->license_type_id,
                'license_number' => $request->license_number,
                'license_issued_at' => $request->license_issued_at,
                'license_expires_at' => $request->license_expires_at,
                'professional_card_number' => $request->professional_card_number,
                'years_experience' => $request->years_experience,
                'iban' => $request->iban ?: $company->iban,
                'bic' => $request->bic ?: $company->bic,
                'bank_account_holder' => $request->bank_account_holder ?: ($company->bank_account_holder ?: $company->legal_name),
                'employment_type' => 'company_employed',
                'max_passengers' => $request->max_passengers,
                'bio' => $request->bio,
                'is_available' => true,
                'is_verified' => true,
                'verified_at' => now(),
            ]);

            $company->increment('active_drivers');

            return $driver;
        });

        $this->notificationService->sendDriverCreatedByCompanyNotification($driverProfile->user, $company, $password);

        return $this->sendResponse(
            new DriverProfileResource($driverProfile->load('user')),
            'Chauffeur créé avec succès.'
        );
    }
}
