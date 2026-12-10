<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantAuditLogger
{
    public function record(
        string $action,
        ?int $tenantId,
        ?int $actorUserId,
        array $metadata = [],
        ?Request $request = null,
    ): void {
        $request ??= app()->bound('request') ? request() : null;

        DB::table('tenant_audit_logs')->insert([
            'tenant_id' => $tenantId,
            'actor_user_id' => $actorUserId,
            'action' => $action,
            'metadata' => $metadata ? json_encode($metadata, JSON_THROW_ON_ERROR) : null,
            'ip_address' => $request?->ip(),
            'request_id' => $request?->attributes->get('request_id'),
            'created_at' => now(),
        ]);
    }
}
