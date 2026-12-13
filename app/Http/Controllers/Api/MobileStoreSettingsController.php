<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Services\EntitlementService;
use App\Services\StoreAccessService;
use App\Support\StoreArchetypes;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MobileStoreSettingsController extends Controller
{
    private const PAYMENT_METHODS = ['cash', 'gcash', 'maya', 'bank_transfer'];

    public function update(
        Request $request,
        StoreAccessService $storeAccess,
        EntitlementService $entitlements,
    ): JsonResponse {
        $user = $request->user();
        abort_unless(in_array($user->role, ['tenant_admin', 'manager'], true), 403);

        $editableFields = $user->role === 'manager'
            ? ['allow_negative_stock', 'require_pin_for_line_void']
            : [
                'store_name', 'store_address', 'contact_number', 'store_mode',
                'receipt_footer', 'receipt_header_note', 'receipt_address',
                'receipt_contact', 'receipt_tin', 'receipt_footer_note',
                'receipt_paper_width', 'payment_config', 'allow_negative_stock',
                'require_pin_for_line_void', 'vat_registered', 'vat_rate',
            ];
        $allowedFields = ['store_uuid', 'updated_at', ...$editableFields];
        $unexpectedFields = array_diff(array_keys($request->all()), $allowedFields);

        if ($unexpectedFields !== []) {
            throw ValidationException::withMessages(array_fill_keys(
                $unexpectedFields,
                ['This setting is not available for your role.'],
            ));
        }

        $rules = [
            'store_uuid' => ['required', 'uuid'],
            'updated_at' => ['present', 'nullable', 'date'],
        ];

        if ($user->role === 'manager') {
            $rules += [
                'allow_negative_stock' => ['sometimes', 'boolean'],
                'require_pin_for_line_void' => ['sometimes', 'boolean'],
            ];
        } else {
            $rules += [
                'store_name' => ['sometimes', 'required', 'string', 'max:255'],
                'store_address' => ['sometimes', 'nullable', 'string', 'max:1000'],
                'contact_number' => ['sometimes', 'nullable', 'string', 'max:50'],
                'store_mode' => ['sometimes', 'required', Rule::in(array_keys(StoreArchetypes::presets()))],
                'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:1000'],
                'receipt_header_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
                'receipt_address' => ['sometimes', 'nullable', 'string', 'max:1000'],
                'receipt_contact' => ['sometimes', 'nullable', 'string', 'max:50'],
                'receipt_tin' => ['sometimes', 'nullable', 'string', 'max:50'],
                'receipt_footer_note' => ['sometimes', 'nullable', 'string', 'max:500'],
                'receipt_paper_width' => ['sometimes', 'required', Rule::in(['58mm', '80mm'])],
                'payment_config' => ['sometimes', 'required', 'array:cash,gcash,maya,bank_transfer'],
                'payment_config.*' => ['array:enabled'],
                'payment_config.*.enabled' => ['required', 'boolean'],
                'allow_negative_stock' => ['sometimes', 'boolean'],
                'require_pin_for_line_void' => ['sometimes', 'boolean'],
                'vat_registered' => ['sometimes', 'boolean'],
                'vat_rate' => ['sometimes', 'numeric', 'gt:0', 'max:100'],
            ];
        }

        $data = $request->validate($rules);
        $editableData = array_intersect_key($data, array_flip($editableFields));

        if ($editableData === []) {
            throw ValidationException::withMessages([
                'settings' => ['Submit at least one setting to update.'],
            ]);
        }

        $storeAccess->resolve($user, $data['store_uuid']);
        $tenant = Tenant::query()->findOrFail($user->tenant_id);
        $submittedUpdatedAt = $data['updated_at'] === null
            ? null
            : Carbon::parse($data['updated_at']);

        return DB::transaction(function () use (

            $editableData,
            $entitlements,
            $submittedUpdatedAt,
            $tenant,
            $user,
        ): JsonResponse {
            $settings = StoreSetting::query()->lockForUpdate()->first();

            if ($settings && (
                $submittedUpdatedAt === null
                || ! $settings->updated_at?->equalTo($submittedUpdatedAt)
            )) {
                return $this->conflictResponse($settings);
            }

            if (! $settings) {
                if ($submittedUpdatedAt !== null) {
                    return $this->conflictResponse(null);
                }

                $settings = StoreSetting::query()->create([
                    'store_name' => $tenant->name,
                    'store_mode' => $tenant->store_mode,
                    'payment_config' => ['cash' => ['enabled' => true]],
                ]);
            }

            if ($user->role === 'tenant_admin' && isset($editableData['store_mode'])) {
                $enabledModules = $settings->enabled_modules
                    ?? StoreArchetypes::modulesForPreset($settings->store_mode ?? $tenant->store_mode);
                $enabledModules = array_values(array_unique([
                    ...StoreArchetypes::modulesForPreset($editableData['store_mode']),
                    ...(in_array('loyalty', $enabledModules, true) ? ['loyalty'] : []),
                ]));
                $entitlements->assertModulesAvailable($tenant, $enabledModules);
                $editableData['enabled_modules'] = $enabledModules;
                $tenant->update(['store_mode' => $editableData['store_mode']]);
            }

            if (isset($editableData['payment_config'])) {
                $paymentConfig = $settings->payment_config ?? [];
                foreach (self::PAYMENT_METHODS as $method) {
                    if (isset($editableData['payment_config'][$method])) {
                        $paymentConfig[$method] = [
                            'enabled' => (bool) $editableData['payment_config'][$method]['enabled'],
                        ];
                    }
                }
                $editableData['payment_config'] = $paymentConfig;
            }

            $previousUpdatedAt = $settings->updated_at;
            $settings->fill($editableData);
            if ($previousUpdatedAt !== null) {
                $nextVersion = $previousUpdatedAt->copy()->startOfSecond()->addSecond();
                $currentVersion = now()->startOfSecond();
                $settings->updated_at = $currentVersion->greaterThan($nextVersion)
                    ? $currentVersion
                    : $nextVersion;
            }
            $settings->save();

            return response()->json([
                'store_settings' => $settings->fresh()->only([
                    'store_name', 'store_address', 'contact_number', 'store_mode',
                    'enabled_modules', 'receipt_footer', 'payment_config',
                    'receipt_header_note', 'receipt_address', 'receipt_contact',
                    'receipt_tin', 'receipt_footer_note', 'receipt_paper_width',
                    'allow_negative_stock', 'require_pin_for_line_void',
                    'vat_registered', 'vat_rate', 'updated_at',
                ]),
            ]);
        });
    }

    private function conflictResponse(?StoreSetting $settings): JsonResponse
    {
        return response()->json([
            'message' => 'Workspace settings have changed. Refresh the settings and review the latest values before saving again.',
            'current_updated_at' => $settings?->updated_at?->toIso8601String(),
        ], 409);
    }
}
