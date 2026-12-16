<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Models\Company;
use App\Models\DriverProfile;
use App\Models\Vehicle;
use App\Models\VtcProviderProfile;
use App\Models\VtcVehicleProfile;
use App\Services\AuditLogger;
use App\Services\DocumentComplianceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Document compliance across LCP and VTC: the list of non-compliant
 * accounts (what `report` mode is for), a manual run, and manual
 * block / unblock of drivers, sociétés and vehicles.
 */
class ComplianceController extends BaseController
{
    public function __construct(private DocumentComplianceService $compliance) {}

    /**
     * @tags Admin - Conformité
     *
     * @authenticated
     */
    public function index(): JsonResponse
    {
        return $this->sendResponse([
            'mode' => $this->compliance->mode(),
            'enforce_from' => config('lcp.documents.enforce_from'),
            'warning_days' => (int) config('lcp.documents.expiry_warning_days', 60),
            'rows' => $this->compliance->report(),
        ], 'Conformité des documents.');
    }

    /**
     * Run the daily check now.
     *
     * @tags Admin - Conformité
     *
     * @authenticated
     */
    public function run(): JsonResponse
    {
        $stats = $this->compliance->run();
        AuditLogger::log('compliance.run', 'Contrôle des documents lancé manuellement', tags: ['compliance'], metadata: $stats);

        return $this->sendResponse($stats, 'Contrôle effectué.');
    }

    /**
     * Admin block of an LCP driver, société or vehicle (VTC accounts and
     * vehicles have their own endpoints under /admin/vtc).
     *
     * @tags Admin - Conformité
     *
     * @authenticated
     */
    public function block(Request $request): JsonResponse
    {
        $request->validate([
            'kind' => 'required|in:lcp_driver,lcp_company,lcp_vehicle',
            'id' => 'required|string',
            'reason' => 'required|string|min:3|max:1000',
        ]);

        $subject = $this->find($request->kind, $request->id);
        $subject->update(['blocked_at' => now(), 'block_reason' => $request->reason, 'block_source' => 'admin']);

        AuditLogger::log('compliance.blocked', 'Blocage par l\'administration : '.$this->compliance->label($subject), $subject, tags: ['compliance']);

        return $this->sendResponse(null, 'Blocage enregistré.');
    }

    /**
     * Lift any block (automatic or admin). An automatic block comes back at
     * the next run if the document is still expired.
     *
     * @tags Admin - Conformité
     *
     * @authenticated
     */
    public function unblock(Request $request): JsonResponse
    {
        $request->validate([
            'kind' => 'required|in:lcp_driver,lcp_company,lcp_vehicle,vtc_provider,vtc_vehicle',
            'id' => 'required|string',
        ]);

        $subject = $this->find($request->kind, $request->id);
        $fields = ['blocked_at' => null, 'block_reason' => null, 'block_source' => null];

        if ($subject instanceof VtcProviderProfile) {
            $fields['status'] = 'active';
        } elseif ($subject instanceof VtcVehicleProfile) {
            $fields['status'] = 'validated';
        }

        $subject->update($fields);
        AuditLogger::log('compliance.unblocked', 'Déblocage par l\'administration : '.$this->compliance->label($subject), $subject, tags: ['compliance']);

        return $this->sendResponse(null, 'Blocage levé.');
    }

    private function find(string $kind, string $id): Model
    {
        return match ($kind) {
            'lcp_driver' => DriverProfile::whereKey($id)->firstOrFail(),
            'lcp_company' => Company::where('uuid', $id)->firstOrFail(),
            'lcp_vehicle' => Vehicle::where('uuid', $id)->firstOrFail(),
            'vtc_provider' => VtcProviderProfile::where('uuid', $id)->firstOrFail(),
            'vtc_vehicle' => VtcVehicleProfile::where('uuid', $id)->firstOrFail(),
        };
    }
}
