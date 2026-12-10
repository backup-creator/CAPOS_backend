<?php

namespace App\Filament\Resources\Subscriptions;

use App\Filament\Resources\Subscriptions\Pages\ManageSubscriptions;
use App\Models\Scopes\TenantScope;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\SubscriptionLifecycleService;
use App\Services\TenantAuditLogger;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class SubscriptionResource extends Resource
{
    protected static ?string $model = Subscription::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|\UnitEnum|null $navigationGroup = 'Billing';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('tenant.name')->label('Tenant')->searchable()->sortable(),
                TextColumn::make('plan.name')->label('Plan')->badge(),
                TextColumn::make('billing_cycle')->badge(),
                TextColumn::make('status')->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'active' => 'success',
                        'trialing' => 'info',
                        'past_due' => 'warning',
                        'canceled' => 'gray',
                        default => 'gray',
                    }),
                TextColumn::make('trial_ends_at')->dateTime()->sortable(),
                TextColumn::make('current_period_end')->label('Period ends')->dateTime()->sortable(),
                TextColumn::make('grace_ends_at')->label('Grace ends')->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    'trialing' => 'Trialing',
                    'active' => 'Active',
                    'past_due' => 'Past due',
                    'canceled' => 'Canceled',
                ]),
                SelectFilter::make('billing_cycle')->options([
                    'monthly' => 'Monthly',
                    'annual' => 'Annual',
                ]),
                SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->options(fn (): array => Tenant::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable(),
            ])
            ->recordActions([
                Action::make('simulateTrialExpiry')
                    ->label('Simulate Trial Expiry')
                    ->requiresConfirmation()
                    ->visible(fn (Subscription $record): bool => $record->status === 'trialing')
                    ->action(function (Subscription $record): void {
                        $record->update(['trial_ends_at' => now()->subSecond()]);
                        app(SubscriptionLifecycleService::class)->processExpired();
                    }),
                Action::make('simulatePaymentFailure')
                    ->label('Simulate Payment Failure')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (Subscription $record): bool => $record->status !== 'canceled')
                    ->action(function (Subscription $record): void {
                        DB::transaction(function () use ($record): void {
                            $record->update([
                                'status' => 'past_due',
                                'grace_ends_at' => now()->addDays(7),
                                'cancel_at_period_end' => false,
                            ]);
                            app(TenantAuditLogger::class)->record(
                                'subscription.payment_failed_simulated',
                                $record->tenant_id,
                                auth()->id(),
                            );
                        });
                    }),
                Action::make('simulatePaymentRecovery')
                    ->label('Simulate Payment Recovery')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Subscription $record): bool => $record->status === 'past_due')
                    ->action(function (Subscription $record): void {
                        DB::transaction(function () use ($record): void {
                            $record->update([
                                'status' => 'active',
                                'trial_ends_at' => null,
                                'grace_ends_at' => null,
                                'cancel_at_period_end' => false,
                                'canceled_at' => null,
                                'current_period_start' => now(),
                                'current_period_end' => now()->addMonth(),
                            ]);
                            app(TenantAuditLogger::class)->record(
                                'subscription.payment_recovered_simulated',
                                $record->tenant_id,
                                auth()->id(),
                            );
                        });
                    }),
                Action::make('cancelSubscription')
                    ->label('Cancel Subscription')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Subscription $record): bool => $record->status !== 'canceled')
                    ->action(function (Subscription $record): void {
                        DB::transaction(function () use ($record): void {
                            $record->update([
                                'status' => 'canceled',
                                'cancel_at_period_end' => false,
                                'canceled_at' => now(),
                            ]);
                            app(TenantAuditLogger::class)->record(
                                'subscription.canceled_by_platform',
                                $record->tenant_id,
                                auth()->id(),
                            );
                        });
                    }),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSubscriptions::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes([TenantScope::class]);
    }
}
