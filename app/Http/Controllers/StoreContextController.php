<?php

namespace App\Http\Controllers;

use App\Services\StoreAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StoreContextController extends Controller
{
    public function update(Request $request, StoreAccessService $storeAccess): RedirectResponse
    {
        $data = $request->validate([
            'store_uuid' => ['required', 'uuid'],
            'return_to' => ['nullable', 'string', 'max:2048'],
        ]);
        $storeAccess->resolve($request->user(), $data['store_uuid']);

        return redirect()->to($this->safeReturnPath($data['return_to'] ?? null));
    }

    private function safeReturnPath(?string $returnTo): string
    {
        if (
            $returnTo === null
            || ! str_starts_with($returnTo, '/')
            || str_starts_with($returnTo, '//')
            || str_contains($returnTo, '\\')
            || str_contains($returnTo, "\r")
            || str_contains($returnTo, "\n")
        ) {
            return route('dashboard');
        }

        $components = parse_url($returnTo);
        if ($components === false || isset($components['scheme']) || isset($components['host'])) {
            return route('dashboard');
        }

        return $returnTo;
    }
}
