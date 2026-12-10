<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessDay;
use App\Models\Shift;
use App\Models\User;
use App\Services\PosPinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosShiftController extends Controller
{
    public function start(Request $request, PosPinService $pins): JsonResponse
    {
        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'pin' => ['required', 'digits_between:4,6'],
            'cashier_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('tenant_id', $request->user()->tenant_id)->where('is_active', true),
            ],
            'opening_cash' => ['required', 'numeric', 'min:0'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        $cashierId = (int) ($data['cashier_id'] ?? $request->user()->id);
        $this->authorizeCashierSelection($request->user(), $cashierId);
        $cashier = $this->requirePinMatch($pins, $data['pin'], $cashierId);

        $shift = DB::transaction(function () use ($data, $cashier): Shift {
            $existing = Shift::query()->where('uuid', $data['uuid'])->lockForUpdate()->first();
            if ($existing) {
                if ($existing->cashier_id !== $cashier->id || $existing->status !== 'open') {
                    throw ValidationException::withMessages(['shift' => ['This shift reference is already in use.']]);
                }

                return $existing;
            }

            $businessDay = BusinessDay::query()->where('status', 'open')->lockForUpdate()->first();
            if (! $businessDay) {
                throw ValidationException::withMessages([
                    'business_day' => ['Start the business day before opening a cashier shift.'],
                ]);
            }

            $activeShift = Shift::query()
                ->where('cashier_id', $cashier->id)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();
            if ($activeShift) {
                throw ValidationException::withMessages(['shift' => ['This team member already has an open shift.']]);
            }

            $shift = Shift::create([
                'uuid' => $data['uuid'],
                'cashier_id' => $cashier->id,
                'business_day_id' => $businessDay->id,
                'device_name' => $data['device_name'] ?? null,
                'opened_at' => now(),
                'opening_cash' => $data['opening_cash'],
                'expected_cash' => $data['opening_cash'],
                'status' => 'open',
            ]);
            $businessDay->increment('opening_float_total', (float) $data['opening_cash']);

            return $shift->refresh();
        });

        return response()->json(['shift' => $this->shiftPayload($shift)], 201);
    }

    public function end(Request $request, string $uuid, PosPinService $pins): JsonResponse
    {
        $data = $request->validate([
            'pin' => ['required', 'digits_between:4,6'],
            'user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('tenant_id', $request->user()->tenant_id)->where('is_active', true),
            ],
            'actual_cash' => ['required', 'numeric', 'min:0'],
        ]);

        $shift = DB::transaction(function () use ($request, $data, $pins, $uuid): Shift {
            $shift = Shift::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            if ($shift->status === 'closed') {
                throw ValidationException::withMessages(['shift' => ['This shift is already closed.']]);
            }

            $matches = $pins->matchingUsers($data['pin'], $data['user_id'] ?? null);
            $matchedUser = $matches->first(fn (User $user): bool => $user->id === $shift->cashier_id || $user->role === 'tenant_admin');
            if (! $matchedUser) {
                throw ValidationException::withMessages(['pin' => ['Use the cashier PIN or a workspace admin PIN to end this shift.']]);
            }
            if ($request->user()->role !== 'tenant_admin' && $request->user()->id !== $shift->cashier_id) {
                abort(403);
            }

            $expectedCash = (float) $shift->opening_cash + (float) $shift->total_cash_sales
                + (float) $shift->total_cash_in - (float) $shift->total_cash_out;
            $shift->update([
                'closed_at' => now(),
                'actual_cash' => $data['actual_cash'],
                'expected_cash' => $expectedCash,
                'short_over' => (float) $data['actual_cash'] - $expectedCash,
                'status' => 'closed',
            ]);

            return $shift->refresh();
        });

        return response()->json([
            'shift' => $this->shiftPayload($shift),
            'cash_variance' => $shift->short_over,
            'digital_payment_total' => $shift->total_ewallet_sales,
        ]);
    }

    private function requirePinMatch(PosPinService $pins, string $pin, int $cashierId): User
    {
        $cashier = $pins->matchingUsers($pin, $cashierId)->first();
        if (! $cashier) {
            throw ValidationException::withMessages(['pin' => ['That POS PIN does not match the selected active team member.']]);
        }

        return $cashier;
    }

    private function authorizeCashierSelection(User $actor, int $cashierId): void
    {
        abort_unless($actor->role === 'tenant_admin' || $actor->id === $cashierId, 403);
    }

    private function shiftPayload(Shift $shift): array
    {
        return $shift->only([
            'uuid', 'cashier_id', 'business_day_id', 'device_name', 'opened_at', 'closed_at', 'opening_cash',
            'total_cash_sales', 'total_ewallet_sales', 'total_cash_in', 'total_cash_out',
            'expected_cash', 'actual_cash', 'short_over', 'status', 'notes',
        ]);
    }
}
