<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shift;
use App\Models\Tenant;
use App\Services\EntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShiftSummaryController extends Controller
{
    public function show(Request $request, string $uuid, EntitlementService $entitlements): JsonResponse
    {
        $shift = Shift::with(['cashier', 'cashMovements', 'sales.items', 'sales.payments'])
            ->where('uuid', $uuid)
            ->firstOrFail();

        abort_unless(
            $request->user()->role === 'tenant_admin' || $shift->cashier_id === $request->user()->id,
            403
        );

        $completedSales = $shift->sales->where('status', 'completed');
        $payments = $completedSales->flatMap->payments;

        $totals = [
            'opening_cash' => (float) $shift->opening_cash,
            'cash_sales' => (float) $payments->where('method', 'cash')->sum('amount'),
            'ewallet_sales' => (float) $payments->whereIn('method', ['gcash', 'maya', 'bank_transfer'])->sum('amount'),
            'cash_in' => (float) $shift->total_cash_in,
            'cash_out' => (float) $shift->total_cash_out,
            'expected_cash' => (float) $shift->opening_cash + (float) $payments->where('method', 'cash')->sum('amount')
                + (float) $shift->total_cash_in - (float) $shift->total_cash_out,
            'actual_cash' => $shift->actual_cash,
            'transaction_count' => $completedSales->count(),
            'grand_total' => (float) $completedSales->sum('grand_total'),
        ];
        $shiftPayload = $shift->only([
            'uuid', 'status', 'opened_at', 'closed_at', 'opening_cash', 'total_cash_sales',
            'total_ewallet_sales', 'total_cash_in', 'total_cash_out', 'expected_cash', 'actual_cash',
        ]);
        if ($entitlements->planFor(Tenant::query()->findOrFail($request->user()->tenant_id))->reports_level === 'full') {
            $totals['short_over'] = $shift->short_over;
            $shiftPayload['short_over'] = $shift->short_over;
        } else {
            unset($shiftPayload['short_over']);
        }

        return response()->json([
            'shift' => $shiftPayload,
            'totals' => $totals,
            'reading' => $shift->status === 'closed' ? 'Z-Reading' : 'X-Reading',
            'generated_at' => now()->toIso8601String(),
        ]);
    }
}
