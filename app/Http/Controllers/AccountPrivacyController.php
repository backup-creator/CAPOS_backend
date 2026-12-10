<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantAuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AccountPrivacyController extends Controller
{
    public function export(Request $request): StreamedResponse
    {
        $format = $request->validate(['format' => ['nullable', 'in:json,csv']])['format'] ?? 'json';
        $tenantId = (int) $request->user()->tenant_id;
        $datasets = [
            'tenant' => Tenant::query()->findOrFail($tenantId)->only(['uuid', 'name', 'store_mode', 'created_at']),
            'users' => User::query()->get(['id', 'name', 'email', 'role', 'is_active', 'created_at']),
            'store_settings' => DB::table('store_settings')->where('tenant_id', $tenantId)->get(),
            'categories' => DB::table('categories')->where('tenant_id', $tenantId)->whereNull('deleted_at')->get(),
            'products' => DB::table('products')->where('tenant_id', $tenantId)->whereNull('deleted_at')->get(),
            'product_variants' => DB::table('product_variants')->where('tenant_id', $tenantId)->get(),
            'modifiers' => DB::table('modifiers')->where('tenant_id', $tenantId)->get(),
            'shifts' => DB::table('shifts')->where('tenant_id', $tenantId)->get(),
            'cash_movements' => DB::table('cash_movements')->where('tenant_id', $tenantId)->get(),
            'sales' => DB::table('sales')->where('tenant_id', $tenantId)->get(),
            'sale_items' => DB::table('sale_items')->where('tenant_id', $tenantId)->get(),
            'payments' => DB::table('payments')->where('tenant_id', $tenantId)->get(),
            'inventory_logs' => DB::table('inventory_logs')->where('tenant_id', $tenantId)->get(),
            'customers' => DB::table('customers')->where('tenant_id', $tenantId)->get(),
            'loyalty_programs' => DB::table('loyalty_programs')->where('tenant_id', $tenantId)->get(),
            'loyalty_transactions' => DB::table('loyalty_transactions')->where('tenant_id', $tenantId)->get(),
        ];

        if ($format === 'json') {
            return response()->streamDownload(
                static function () use ($datasets): void {
                    echo json_encode($datasets, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                },
                'workspace-data-export.json',
                ['Content-Type' => 'application/json; charset=utf-8'],
            );
        }

        return response()->streamDownload(static function () use ($datasets): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['dataset', 'record']);

            foreach ($datasets as $name => $records) {
                foreach ($name === 'tenant' ? [$records] : $records as $record) {
                    fputcsv($output, [$name, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
                }
            }

            fclose($output);
        }, 'workspace-data-export.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    public function destroy(Request $request, TenantAuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string'],
            'confirmation' => ['required', 'in:DELETE'],
        ]);
        abort_unless(Hash::check($data['password'], $request->user()->password), 403, 'Password confirmation failed.');

        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        DB::transaction(function () use ($tenant): void {
            $tenant->update([
                'status' => 'pending_deletion',
                'deletion_requested_at' => now(),
            ]);
            User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->each(
                fn (User $user) => $user->tokens()->delete(),
            );
        });
        $audit->record('tenant.deletion_requested', $tenant->id, $request->user()->id, ['retention_days' => 30], $request);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('home')->with('success', 'The workspace is disabled and queued for deletion after the required retention period.');
    }

    public function consent(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'analytics' => ['required', 'boolean'],
            'marketing' => ['required', 'boolean'],
            'policy_version' => ['required', 'string', 'max:30'],
        ]);

        DB::table('consent_records')->insert([
            'tenant_id' => $request->user()?->tenant_id,
            'user_id' => $request->user()?->id,
            'categories' => json_encode([
                'essential' => true,
                'analytics' => $data['analytics'],
                'marketing' => $data['marketing'],
            ], JSON_THROW_ON_ERROR),
            'policy_version' => $data['policy_version'],
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);

        return back();
    }
}
