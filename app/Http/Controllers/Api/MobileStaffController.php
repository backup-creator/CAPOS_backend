<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PosPinService;
use App\Services\SaaS\PlanEntitlementService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MobileStaffController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        $staff = User::query()
            ->with('stores:id,store_uuid,name')
            ->orderBy('name')
            ->get()
            ->map(fn (User $user): array => $this->staffPayload($user))
            ->values();

        $stores = Store::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->orderBy('name')
            ->get(['store_uuid', 'name'])
            ->map(fn (Store $store): array => $store->only(['store_uuid', 'name']))
            ->values();

        return response()->json(['staff' => $staff, 'stores' => $stores]);
    }

    public function store(
        Request $request,
        PosPinService $pins,
        PlanEntitlementService $entitlements,
    ): JsonResponse {
        $this->authorizeOwner($request);

        return $this->save($request, $pins, $entitlements, null);
    }

    public function update(
        Request $request,
        int $user,
        PosPinService $pins,
        PlanEntitlementService $entitlements,
    ): JsonResponse {
        $this->authorizeOwner($request);
        $user = User::query()->findOrFail($user);

        return $this->save($request, $pins, $entitlements, $user);
    }

    public function updatePins(Request $request, int $user, PosPinService $pins): JsonResponse
    {
        $this->authorizeOwner($request);
        $user = User::query()->findOrFail($user);
        $submittedFields = array_intersect(array_keys($request->all()), [
            'manager_pin', 'pos_pin', 'clear_manager_pin', 'clear_pos_pin',
        ]);
        if ($submittedFields === []) {
            throw ValidationException::withMessages([
                'pin' => ['Submit a Manager PIN or POS PIN change.'],
            ]);
        }

        $data = $request->validate([
            'manager_pin' => ['sometimes', 'nullable', 'digits_between:4,6'],
            'pos_pin' => ['sometimes', 'nullable', 'digits_between:4,6'],
            'clear_manager_pin' => ['sometimes', 'boolean'],
            'clear_pos_pin' => ['sometimes', 'boolean'],
        ]);
        $this->validatePinAssignments($data, $user, $pins);

        DB::transaction(function () use ($data, $pins, $request, $user): void {
            $this->applyPinChanges($user, $data, $request, $pins);
        });

        return response()->json(['staff' => $this->staffPayload($user->fresh()->load('stores'))]);
    }

    private function save(
        Request $request,
        PosPinService $pins,
        PlanEntitlementService $entitlements,
        ?User $managedUser,
    ): JsonResponse {
        $data = $request->validate($this->staffRules($request, $managedUser));
        $this->validatePinAssignments($data, $managedUser, $pins);
        $willBeActive = $data['is_active'] ?? $managedUser?->is_active ?? true;
        if ($willBeActive && ($managedUser === null || ! $managedUser->is_active)) {
            $this->assertStaffSeatCapacity($request, $entitlements);
        }

        $tenantId = (int) $request->user()->tenant_id;
        $emailNeedsVerification = $managedUser === null || $managedUser->email !== $data['email'];
        $staff = DB::transaction(function () use (
            $data,
            $emailNeedsVerification,
            $managedUser,
            $pins,
            $request,
            $tenantId,
        ): User {
            $attributes = [
                'name' => $data['name'],
                'email' => $data['email'],
                'role' => $data['role'],
                'is_active' => $data['is_active'] ?? $managedUser?->is_active ?? true,
                'commission_rate' => $data['commission_rate'] ?? $managedUser?->commission_rate ?? 0,
            ];
            if (! empty($data['password'])) {
                $attributes['password'] = Hash::make($data['password']);
            }
            if ($data['role'] === 'tenant_user') {
                $attributes['pin_hash'] = null;
            } elseif (! empty($data['manager_pin'])) {
                $attributes['pin_hash'] = Hash::make($data['manager_pin']);
            } elseif ($request->boolean('clear_manager_pin')) {
                $attributes['pin_hash'] = null;
            }
            if ($managedUser !== null && $emailNeedsVerification) {
                $attributes['email_verified_at'] = null;
            }

            $staff = $managedUser;
            if ($staff === null) {
                $staff = User::query()->create([
                    ...$attributes,
                    'password' => $attributes['password'] ?? Hash::make($data['password']),
                ]);
            } else {
                $staff->update($attributes);
            }

            $storeIds = $data['role'] === 'tenant_admin'
                ? []
                : (array_key_exists('store_uuids', $data)
                    ? Store::query()
                        ->where('tenant_id', $tenantId)
                        ->whereIn('store_uuid', $data['store_uuids'])
                        ->pluck('id')
                        ->mapWithKeys(fn (int $storeId): array => [
                            $storeId => ['tenant_id' => $tenantId],
                        ])
                        ->all()
                    : $staff->stores()
                        ->get()
                        ->mapWithKeys(fn (Store $store): array => [
                            $store->id => ['tenant_id' => $tenantId],
                        ])
                        ->all());
            $staff->stores()->sync($storeIds);
            $this->applyPinChanges($staff, $data, $request, $pins);

            return $staff;
        });

        if ($emailNeedsVerification) {
            event(new Registered($staff));
        }

        return response()->json([
            'staff' => $this->staffPayload($staff->fresh()->load('stores')),
        ], $managedUser ? 200 : 201);
    }

    private function assertStaffSeatCapacity(
        Request $request,
        PlanEntitlementService $entitlements,
    ): void {
        $tenant = Tenant::query()->findOrFail((int) $request->user()->tenant_id);
        $violation = $entitlements->limitViolation($tenant, 'max_users');

        if ($violation === null) {
            return;
        }

        $limit = $violation['error']['limit_value'];
        $planName = $entitlements->plan($tenant)['name'];
        throw ValidationException::withMessages([
            'user_limit' => [
                "{$planName} allows up to {$limit} staff seats. Upgrade the workspace plan to add or activate more staff.",
            ],
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function staffRules(Request $request, ?User $managedUser): array
    {
        $isRegularStaff = $request->input('role') === 'tenant_user';
        $storeRules = $request->input('role') === 'tenant_admin'
            ? ['nullable', 'array']
            : [
                Rule::requiredIf($managedUser === null || $managedUser->role !== $request->input('role')),
                'sometimes',
                'array',
                'min:1',
            ];

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($managedUser?->id),
            ],
            'role' => ['required', Rule::in(['tenant_admin', 'manager', 'tenant_user'])],
            'password' => [$managedUser ? 'nullable' : 'required', 'string', 'min:8'],
            'manager_pin' => [
                Rule::excludeIf($isRegularStaff),
                'nullable',
                'digits_between:4,6',
            ],
            'pos_pin' => ['nullable', 'digits_between:4,6'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'clear_manager_pin' => [
                Rule::excludeIf($isRegularStaff),
                'sometimes',
                'boolean',
            ],
            'clear_pos_pin' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'store_uuids' => $storeRules,
            'store_uuids.*' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validatePinAssignments(array $data, ?User $managedUser, PosPinService $pins): void
    {
        $tenantId = (int) ($managedUser?->tenant_id ?? request()->user()->tenant_id);
        $pinErrors = [];
        $role = $data['role'] ?? $managedUser?->role;

        if ($role !== 'tenant_user'
            && ! empty($data['manager_pin'])
            && $pins->isManagerPinAssignedToAnotherActiveUser(
                $data['manager_pin'],
                $tenantId,
                $managedUser?->id,
            )) {
            $pinErrors['manager_pin'] = ['This Manager PIN is already assigned to another active user.'];
        }

        if (! empty($data['pos_pin'])
            && $pins->isPosPinAssignedToAnotherActiveUser(
                $data['pos_pin'],
                $tenantId,
                $managedUser?->id,
            )) {
            $pinErrors['pos_pin'] = ['This POS PIN is already assigned to another active user.'];
        }

        if ($role === 'tenant_user'
            && (! empty($data['manager_pin']) || ! empty($data['clear_manager_pin']))) {
            $pinErrors['manager_pin'] = ['Staff members cannot have a Manager PIN.'];
        }

        if ($pinErrors !== []) {
            throw ValidationException::withMessages($pinErrors);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyPinChanges(
        User $staff,
        array $data,
        Request $request,
        PosPinService $pins,
    ): void {
        if ($staff->role === 'tenant_user') {
            $staff->forceFill(['pin_hash' => null])->save();
        } elseif (! empty($data['manager_pin'])) {
            $staff->forceFill(['pin_hash' => Hash::make($data['manager_pin'])])->save();
        } elseif ($request->boolean('clear_manager_pin')) {
            $staff->forceFill(['pin_hash' => null])->save();
        }

        if (! empty($data['pos_pin'])) {
            $pins->setPin($staff, $data['pos_pin']);
        } elseif ($request->boolean('clear_pos_pin')) {
            $pins->setPin($staff, null);
        }
    }

    private function authorizeOwner(Request $request): void
    {
        abort_unless($request->user()->role === 'tenant_admin', 403);
    }

    /**
     * @return array<string, mixed>
     */
    private function staffPayload(User $user): array
    {
        return [
            ...$user->only(['id', 'name', 'email', 'role', 'is_active', 'commission_rate']),
            'has_manager_pin' => $user->pin_hash !== null,
            'has_pin' => $user->pin_hash !== null,
            'has_pos_pin' => $user->pos_pin_hash !== null,
            'store_uuids' => $user->stores->pluck('store_uuid')->values(),
        ];
    }
}
