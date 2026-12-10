<?php

namespace App\Filament\Resources\Tenants;

use App\Filament\Resources\Tenants\Pages\ManageTenants;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\TenantAuditLogger;
use App\Support\StoreArchetypes;
use App\Support\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class TenantResource extends Resource
{
    protected static ?string $model = Tenant::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|\UnitEnum|null $navigationGroup = 'Platform';

    protected static ?string $modelLabel = 'tenant workspace';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Organization')->searchable()->sortable(),
                TextColumn::make('slug')->searchable()->toggleable(),
                TextColumn::make('store_mode')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (string $state): string => StoreArchetypes::presets()[$state]['label'] ?? $state),
                TextColumn::make('latestSubscription.plan.name')
                    ->label('Current plan')->badge()->default('Unassigned')->color('primary'),
                TextColumn::make('latestSubscription.status')
                    ->label('Subscription')->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'active' => 'success',
                        'trialing' => 'info',
                        'past_due' => 'warning',
                        'canceled' => 'gray',
                        default => 'gray',
                    }),
                TextColumn::make('users_count')
                    ->label('Users / limit')
                    ->formatStateUsing(fn ($state, Tenant $record): string => $state.' / '.(
                        $record->latestSubscription?->plan?->max_users ?? 'Unlimited'
                    ))
                    ->sortable(),
                TextColumn::make('monthly_sales_count')
                    ->label('Monthly sales / limit')
                    ->formatStateUsing(fn ($state, Tenant $record): string => $state.' / '.(
                        $record->latestSubscription?->plan?->max_records_per_month ?? '—'
                    ))
                    ->sortable(),
                TextColumn::make('storage_used_bytes')
                    ->label('Storage / limit')
                    ->formatStateUsing(fn ($state, Tenant $record): string => number_format(((int) $state) / 1048576, 2).' MB / '.(
                        $record->latestSubscription?->plan?->max_storage_mb ?? '—'
                    ).' MB')
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'active' ? 'success' : 'danger'),
                TextColumn::make('created_at')->dateTime()->sortable()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    'active' => 'Active',
                    'suspended' => 'Suspended',
                ]),
                SelectFilter::make('plan')
                    ->options(fn (): array => Plan::query()->orderBy('monthly_price')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, $planId): Builder => $query->whereHas(
                            'latestSubscription',
                            fn (Builder $subscriptionQuery): Builder => $subscriptionQuery->where('plan_id', $planId),
                        ),
                    )),
                SelectFilter::make('store_mode')->options(
                    collect(StoreArchetypes::presets())->map(fn (array $preset): string => $preset['label'])->all(),
                ),
            ])
            ->recordActions([
                Action::make('toggleStatus')
                    ->label(fn (Tenant $record): string => $record->status === 'active' ? 'Suspend' : 'Unsuspend')
                    ->color(fn (Tenant $record): string => $record->status === 'active' ? 'danger' : 'success')
                    ->requiresConfirmation()
                    ->visible(fn (Tenant $record): bool => in_array($record->status, ['active', 'suspended'], true))
                    ->action(function (Tenant $record): void {
                        DB::transaction(function () use ($record): void {
                            $suspending = $record->status === 'active';
                            $record->update([
                                'status' => $suspending ? 'suspended' : 'active',
                                'deletion_requested_at' => $suspending ? $record->deletion_requested_at : null,
                            ]);

                            if ($suspending) {
                                User::withoutGlobalScopes([TenantScope::class])
                                    ->where('tenant_id', $record->id)
                                    ->get()
                                    ->each(fn (User $user) => $user->tokens()->delete());
                            }

                            app(TenantAuditLogger::class)->record(
                                'tenant.status_changed',
                                $record->id,
                                auth()->id(),
                                ['status' => $record->status],
                                request(),
                            );
                        });
                    }),
                Action::make('changePlan')
                    ->label('Change plan')
                    ->color('info')
                    ->schema([
                        Select::make('plan_id')
                            ->label('Plan')
                            ->options(fn (): array => Plan::query()->orderBy('monthly_price')->pluck('name', 'id')->all())
                            ->searchable()
                            ->required(),
                    ])
                    ->fillForm(fn (Tenant $record): array => [
                        'plan_id' => $record->latestSubscription?->plan_id,
                    ])
                    ->action(function (Tenant $record, array $data): void {
                        DB::transaction(function () use ($record, $data): void {
                            $subscription = $record->latestSubscription;

                            if ($subscription) {
                                $subscription->update(['plan_id' => $data['plan_id']]);
                            } else {
                                app(TenantContext::class)->run((int) $record->id, fn () => $record->subscriptions()->create([
                                    'plan_id' => $data['plan_id'],
                                    'billing_cycle' => 'monthly',
                                    'status' => 'active',
                                    'current_period_start' => now(),
                                    'current_period_end' => now()->addMonth(),
                                ]));
                            }

                            app(TenantAuditLogger::class)->record(
                                'tenant.plan_changed',
                                $record->id,
                                auth()->id(),
                                ['plan_id' => (int) $data['plan_id']],
                                request(),
                            );
                        });
                    }),
                Action::make('viewUsage')
                    ->label('View usage')
                    ->modalHeading(fn (Tenant $record): string => "Usage details: {$record->name}")
                    ->modalContent(fn (Tenant $record) => view('filament.resources.tenants.usage-modal', [
                        'tenant' => $record,
                        'plan' => $record->latestSubscription?->plan,
                        'usage' => app(EntitlementService::class)->usage($record),
                        'invoices' => Invoice::withoutGlobalScopes([TenantScope::class])
                            ->with('plan')
                            ->where('tenant_id', $record->id)
                            ->latest()
                            ->limit(5)
                            ->get(),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageTenants::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $monthStart = now()->startOfMonth();
        $nextMonth = $monthStart->copy()->addMonth();

        return parent::getEloquentQuery()
            ->withoutGlobalScopes([TenantScope::class])
            ->with('latestSubscription.plan')
            ->select('tenants.*')
            ->addSelect([
                'users_count' => DB::table('users')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('users.tenant_id', 'tenants.id'),
                'monthly_sales_count' => DB::table('sales')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('sales.tenant_id', 'tenants.id')
                    ->where('sales.sold_at', '>=', $monthStart)
                    ->where('sales.sold_at', '<', $nextMonth),
            ]);
    }
}
