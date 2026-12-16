<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Request;

class AuditLogger
{
    /**
     * Log an action performed by an administrator, employee, or user.
     */
    public static function log(
        string $event,
        string $description,
        ?Model $auditable = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        array $tags = [],
        array $metadata = []
    ): ?AuditLog {
        try {
            $user = Auth::user();
            $userTypeName = $user?->userType?->name ?? 'system';
            if ($user && isset($user->metadata['employee_role'])) {
                $userTypeName = $user->metadata['employee_role'];
            }

            return AuditLog::create([
                'user_id' => $user?->id,
                'user_type' => $userTypeName,
                'auditable_type' => $auditable ? get_class($auditable) : null,
                'auditable_id' => $auditable?->id,
                'event' => $event,
                'action_description' => $description,
                'old_values' => $oldValues,
                'new_values' => $newValues,
                'ip_address' => Request::ip(),
                'user_agent' => substr(Request::userAgent() ?? '', 0, 255),
                'request_url' => substr(Request::fullUrl() ?? '', 0, 255),
                'request_method' => Request::method(),
                'tags' => $tags,
                'metadata' => $metadata,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Audit logging failed: '.$e->getMessage());

            return null;
        }
    }
}
