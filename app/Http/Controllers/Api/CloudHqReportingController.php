<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Reporting\CloudHqReportingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CloudHqReportingController extends Controller
{
    public function summary(Request $request, CloudHqReportingService $reporting): JsonResponse
    {
        $data = $request->validate([
            'store_uuid' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string'],
        ]);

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
}
