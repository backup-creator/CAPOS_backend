<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'app' => 'ok',
            'database' => 'ok',
            'sodium' => extension_loaded('sodium') ? 'ok' : 'failed',
        ];

        try {
            DB::select('SELECT 1');
        } catch (Throwable $exception) {
            $checks['database'] = 'failed';
            Log::error('Health check could not reach the database.', [
                'exception' => $exception,
            ]);
        }

        $healthy = $checks['database'] === 'ok' && $checks['sodium'] === 'ok';

        return response()->json([
            'status' => $healthy ? 'ok' : 'degraded',
            'checks' => $checks,
            'timestamp' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
        ], $healthy ? 200 : 503);
    }
}
