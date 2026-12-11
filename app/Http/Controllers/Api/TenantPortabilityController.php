<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TenantPortabilityController extends Controller
{
    public function export(Request $request): StreamedResponse
    {
        abort_unless($request->user()->role === 'tenant_admin', 403);
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        $payload = [
            'tenant' => $tenant->only(['id', 'uuid', 'name', 'slug', 'status', 'store_mode']),
            'stores' => Store::query()->where('tenant_id', $tenant->id)
                ->get(['id', 'store_uuid', 'name', 'tax_regime', 'vat_rate', 'created_at']),
            'products' => Product::query()->where('tenant_id', $tenant->id)
                ->get(['id', 'name', 'sku', 'barcode', 'selling_price', 'cost_price', 'stock_qty', 'is_active']),
            'shifts' => Shift::query()->where('tenant_id', $tenant->id)
                ->get(['id', 'uuid', 'opened_at', 'closed_at', 'status']),
            'sales_summary' => Sale::query()->where('tenant_id', $tenant->id)
                ->get(['id', 'uuid', 'order_number', 'subtotal', 'grand_total', 'status', 'sold_at']),
            'billing_invoices' => BillingInvoice::query()->where('tenant_id', $tenant->id)
                ->get(['invoice_number', 'plan_code', 'billing_cycle', 'amount_centavos', 'currency', 'status', 'issued_at', 'paid_at']),
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $filename = 'capos-tenant-export-'.$tenant->slug.'-'.now()->format('YmdHis').'.json';

        return response()->streamDownload(
            fn () => print ($json),
            $filename,
            ['Content-Type' => 'application/json'],
        );
    }

    public function delete(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'tenant_admin', 403);
        $data = $request->validate([
            'confirm' => ['required', 'in:DELETE_TENANT'],
        ]);
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);

        DB::transaction(function () use ($tenant): void {
            TenantSubscription::query()->where('tenant_id', $tenant->id)->update([
                'status' => 'cancelled',
                'cancel_at_period_end' => false,
                'cancelled_at' => now(),
            ]);
            User::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->get()
                ->each(function (User $user): void {
                    $user->tokens()->delete();
                    $user->forceFill([
                        'name' => 'Deleted Tenant User',
                        'email' => 'deleted+'.Str::uuid().'@invalid.local',
                        'password' => Hash::make(Str::random(64)),
                        'role' => 'tenant_user',
                        'pin_hash' => null,
                        'pos_pin_hash' => null,
                        'pos_pin_salt' => null,
                        'pos_pin_offline_hash' => null,
                        'remember_token' => null,
                        'is_active' => false,
                    ])->save();
                });
            $tenant->forceFill([
                'status' => 'deleted',
                'deleted_at' => now(),
                'suspension_reason' => 'Tenant account deleted by administrator.',
            ])->save();
        });

        return response()->json([
            'deleted' => true,
            'tenant_id' => $tenant->id,
            'deleted_at' => now()->toIso8601String(),
        ]);
    }
}
