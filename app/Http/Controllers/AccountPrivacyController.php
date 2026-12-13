<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantAuditLogger;
use App\Services\TenantWorkspaceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AccountPrivacyController extends Controller
{
    public function export(Request $request, TenantWorkspaceService $workspaces): StreamedResponse
    {
        $format = $request->validate(['format' => ['nullable', 'in:json,csv']])['format'] ?? 'json';
        $tenant = $workspaces->rootForUser($request->user());
        $tenantIds = $workspaces->tenantIdsForAccount($tenant);
        $datasets = [
            'tenant' => $tenant->only(['uuid', 'name', 'store_mode', 'created_at']),
            'workspaces' => Tenant::query()->whereIn('id', $tenantIds)->get(['uuid', 'name', 'store_mode', 'created_at']),
            'users' => User::withoutGlobalScopes()->whereIn('tenant_id', $tenantIds)->get(['id', 'name', 'email', 'role', 'is_active', 'created_at']),
            'store_settings' => DB::table('store_settings')->whereIn('tenant_id', $tenantIds)->get(),
            'categories' => DB::table('categories')->whereIn('tenant_id', $tenantIds)->whereNull('deleted_at')->get(),
            'products' => DB::table('products')->whereIn('tenant_id', $tenantIds)->whereNull('deleted_at')->get(),
            'product_variants' => DB::table('product_variants')->whereIn('tenant_id', $tenantIds)->get(),
            'modifiers' => DB::table('modifiers')->whereIn('tenant_id', $tenantIds)->get(),
            'shifts' => DB::table('shifts')->whereIn('tenant_id', $tenantIds)->get(),
            'cash_movements' => DB::table('cash_movements')->whereIn('tenant_id', $tenantIds)->get(),
            'sales' => DB::table('sales')->whereIn('tenant_id', $tenantIds)->get(),
            'sale_items' => DB::table('sale_items')->whereIn('tenant_id', $tenantIds)->get(),
            'payments' => DB::table('payments')->whereIn('tenant_id', $tenantIds)->get(),
            'inventory_logs' => DB::table('inventory_logs')->whereIn('tenant_id', $tenantIds)->get(),
            'customers' => DB::table('customers')->whereIn('tenant_id', $tenantIds)->get(),
            'loyalty_programs' => DB::table('loyalty_programs')->whereIn('tenant_id', $tenantIds)->get(),
            'loyalty_transactions' => DB::table('loyalty_transactions')->whereIn('tenant_id', $tenantIds)->get(),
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

    public function destroy(
        Request $request,
        TenantAuditLogger $audit,
        TenantWorkspaceService $workspaces,
    ): RedirectResponse {
        $data = $request->validate([
            'password' => ['required', 'string'],
            'confirmation' => ['required', 'in:DELETE'],
        ]);
        abort_unless(Hash::check($data['password'], $request->user()->password), 403, 'Password confirmation failed.');

        $tenant = $workspaces->rootForUser($request->user());
        $tenantIds = $workspaces->tenantIdsForAccount($tenant);
        DB::transaction(function () use ($tenantIds): void {
            Tenant::query()->whereIn('id', $tenantIds)->update([
                'status' => 'pending_deletion',
                'deletion_requested_at' => now(),
            ]);
            User::withoutGlobalScopes()->whereIn('tenant_id', $tenantIds)->each(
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
