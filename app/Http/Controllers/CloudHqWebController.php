<?php

namespace App\Http\Controllers;

use App\Models\LicensePublicKey;
use App\Models\LicenseSigningRequest;
use App\Models\Store;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CloudHqWebController extends Controller
{
    public function reports(Request $request): Response
    {
        return Inertia::render('cloud-hq/Reports', [
            'canViewPortfolio' => $request->user()->role === 'tenant_admin',
        ]);
    }

    public function licensing(Request $request): Response
    {
        abort_unless($request->user()->role === 'platform_admin', 403);

        $stores = Store::query()
            ->orderBy('name')
            ->get(['id', 'tenant_id', 'store_uuid', 'name']);

        return Inertia::render('cloud-hq/Licensing', [
            'stores' => $stores,
            'publicKeys' => LicensePublicKey::query()->orderBy('key_id')->get(),
            'signingRequests' => LicenseSigningRequest::query()
                ->orderByDesc('id')
                ->limit(100)
                ->get(),
        ]);
    }
}
