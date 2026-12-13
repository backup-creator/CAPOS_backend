<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Reporting\CloudHqReportingService;
use App\Services\TenantWorkspaceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CloudHqReportingController extends Controller
{
    public function summary(Request $request, CloudHqReportingService $reporting): JsonResponse
    {
        $data = $this->validatedFilters($request);

        $summary = $reporting->summary(
            (int) $request->user()->tenant_id,
            $data['store_uuid'] ?? null,
            $data['from'] ?? null,
            $data['to'] ?? null,
        );

        return response()->json([
            'data' => [
                'summary' => $summary,
                'next_cursor' => null,
            ],
            'request_id' => $request->header('X-Request-ID'),
        ]);
    }

    public function portfolio(
        Request $request,
        CloudHqReportingService $reporting,
        TenantWorkspaceService $workspaces,
    ): JsonResponse {
        abort_unless($request->user()->role === 'tenant_admin', 403);
        $data = $this->validatedFilters($request);
        $portfolio = $reporting->portfolioAnalytics(
            $workspaces->workspacesFor($request->user()),
            $data['from'] ?? null,
            $data['to'] ?? null,
        );

        return response()->json([
            'data' => ['portfolio' => $portfolio],
            'request_id' => $request->header('X-Request-ID'),
        ]);
    }

    /**
     * @return array{store_uuid?: string, from?: string, to?: string, per_page?: int, cursor?: string}
     */
    private function validatedFilters(Request $request): array
    {
        return $request->validate([
            'store_uuid' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string'],
        ]);
    }
}
