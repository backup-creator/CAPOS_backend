<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Tenants\TenantResource;
use App\Models\Tenant;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class UsageAlertsWidget extends TableWidget
{
    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => TenantResource::getEloquentQuery()
                ->where(function (Builder $query): void {
                    $query->whereRaw("(
                        SELECT s.status FROM subscriptions s
                        WHERE s.tenant_id = tenants.id
                        ORDER BY s.id DESC LIMIT 1
                    ) = 'past_due'")
                        ->orWhereRaw('(
                            SELECT COUNT(*) FROM users u WHERE u.tenant_id = tenants.id
                        ) >= 0.8 * (
                            SELECT p.max_users FROM subscriptions s
                            JOIN plans p ON p.id = s.plan_id
                            WHERE s.tenant_id = tenants.id
                            ORDER BY s.id DESC LIMIT 1
                        )')
                        ->orWhereRaw('(
                            SELECT COUNT(*) FROM sales s
                            WHERE s.tenant_id = tenants.id
                            AND s.sold_at >= ?
                            AND s.sold_at < ?
                        ) >= 0.8 * (
                            SELECT p.max_records_per_month FROM subscriptions s
                            JOIN plans p ON p.id = s.plan_id
                            WHERE s.tenant_id = tenants.id
                            ORDER BY s.id DESC LIMIT 1
                        )', [now()->startOfMonth(), now()->startOfMonth()->addMonth()])
                        ->orWhereRaw('tenants.storage_used_bytes >= 0.8 * (
                            SELECT p.max_storage_mb * 1048576 FROM subscriptions s
                            JOIN plans p ON p.id = s.plan_id
                            WHERE s.tenant_id = tenants.id
                            ORDER BY s.id DESC LIMIT 1
                        )');
                }))
            ->columns([
                TextColumn::make('name')->label('Tenant')->searchable(),
                TextColumn::make('status')->badge()
                    ->color(fn (string $state): string => $state === 'active' ? 'success' : 'danger'),
                TextColumn::make('latestSubscription.status')
                    ->label('Subscription')->badge()
                    ->color(fn (?string $state): string => $state === 'past_due' ? 'warning' : 'gray'),
                TextColumn::make('users_count')
                    ->label('Staff usage')
                    ->formatStateUsing(fn ($state, Tenant $record): string => $state.' / '.(
                        $record->latestSubscription?->plan?->max_users ?? 'Unlimited'
                    )),
                TextColumn::make('monthly_sales_count')
                    ->label('Monthly sales usage')
                    ->formatStateUsing(fn ($state, Tenant $record): string => $state.' / '.(
                        $record->latestSubscription?->plan?->max_records_per_month ?? '—'
                    )),
                TextColumn::make('storage_used_bytes')
                    ->label('Storage usage')
                    ->formatStateUsing(fn ($state, Tenant $record): string => number_format(((int) $state) / 1048576, 2).' MB / '.(
                        $record->latestSubscription?->plan?->max_storage_mb ?? '—'
                    ).' MB'),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([5, 10, 25])
            ->emptyStateHeading('No usage or billing alerts');
    }
}
