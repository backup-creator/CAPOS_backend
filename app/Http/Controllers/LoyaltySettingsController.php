<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Customer;
use App\Models\LoyaltyProgram;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Services\EntitlementService;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LoyaltySettingsController extends Controller
{
    public function index(Request $request, EntitlementService $entitlements): Response
    {
        $this->authorizeManagement($request);
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        $settings = StoreSetting::query()->first();
        $program = LoyaltyProgram::query()->first();
        $availableModules = $entitlements->availableModules($tenant);

        return Inertia::render('pos/LoyaltySettings', [
            'program' => $program,
            'enabled' => $program?->is_enabled === true
                && in_array('loyalty', $settings?->enabled_modules ?? [], true)
                && in_array('loyalty', $availableModules, true),
            'canUseLoyalty' => in_array('loyalty', $availableModules, true),
            'planName' => $entitlements->planFor($tenant)->name,
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'members' => Customer::query()->orderBy('name')->paginate(25)->withQueryString(),
        ]);
    }

    public function update(Request $request, EntitlementService $entitlements): RedirectResponse
    {
        $this->authorizeManagement($request);
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        $data = $request->validate([
            'is_enabled' => ['required', 'boolean'],
            'program_name' => ['required', 'string', 'max:255'],
            'program_type' => ['sometimes', 'required', Rule::in(['stamps', 'points'])],
            'stamps_required' => ['required', 'integer', 'min:1', 'max:1000'],
            'reward_type' => ['required', Rule::in(['fixed_discount', 'free_item'])],
            'reward_value' => ['required', 'numeric', 'gt:0', 'max:99999999.99'],
            'spend_per_point' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:99999999.99'],
            'point_value_php' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:99999999.99'],
            'qualifying_category_ids' => ['nullable', 'array'],
            'qualifying_category_ids.*' => [
                'integer',
                Rule::exists('categories', 'id')->where('tenant_id', $tenant->id),
            ],
        ]);

        if ($data['is_enabled']) {
            $entitlements->assertModulesAvailable($tenant, ['loyalty']);
        }

        DB::transaction(function () use ($data): void {
            $settings = StoreSetting::query()->firstOrCreate([], [
                'store_name' => 'My Store',
                'store_mode' => 'retail',
                'enabled_modules' => ['retail'],
            ]);
            $enabledModules = array_values(array_filter(
                $settings->enabled_modules ?? [$settings->store_mode],
                fn (string $module): bool => $module !== 'loyalty',
            ));
            if ($data['is_enabled']) {
                $enabledModules[] = 'loyalty';
            }

            $program = LoyaltyProgram::query()->firstOrCreate([]);
            $program->fill($data)->save();
            $settings->update(['enabled_modules' => array_values(array_unique($enabledModules))]);
        });

        return back()->with('success', $data['is_enabled']
            ? 'Loyalty program saved and enabled.'
            : 'Loyalty program saved and disabled.');
    }

    public function storeCustomer(
        Request $request,
        EntitlementService $entitlements,
        LoyaltyService $loyalty,
    ): JsonResponse {
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        abort_unless($loyalty->enabledProgramFor($tenant, $entitlements), 403, 'Loyalty is not enabled for this store.');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'regex:/^09[0-9]{9}$/'],
            'privacy_consent' => ['required', 'accepted'],
        ]);

        $customer = DB::transaction(fn (): Customer => Customer::query()->firstOrCreate(
            ['phone' => $data['phone']],
            [
                'name' => $data['name'],
                'stamps_balance' => 0,
                'lifetime_stamps' => 0,
                'points_balance' => 0,
                'lifetime_points' => 0,
                'total_visits' => 0,
                'privacy_consent_at' => now(),
            ],
        ));

        return response()->json([
            'customer' => $customer->only([
                'id', 'name', 'phone', 'stamps_balance', 'lifetime_stamps', 'points_balance', 'lifetime_points',
                'total_visits', 'privacy_consent_at',
            ]),
        ], $customer->wasRecentlyCreated ? 201 : 200);
    }

    private function authorizeManagement(Request $request): void
    {
        abort_unless($request->user()->role === 'tenant_admin', 403);
    }
}
