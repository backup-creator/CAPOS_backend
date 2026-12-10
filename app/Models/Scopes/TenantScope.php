<?php

namespace App\Models\Scopes;

use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenantId = app(TenantContext::class)->id();

        if ($tenantId === null && $model instanceof User) {
            return;
        }

        if ($tenantId === null && ! app()->runningInConsole()) {
            $request = request();
            $user = $request->bearerToken()
                ? Auth::guard('sanctum')->user()
                : Auth::guard('web')->user();
            $tenantId = $user?->tenant_id;
        }

        if ($tenantId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->qualifyColumn('tenant_id'), $tenantId);
    }
}
