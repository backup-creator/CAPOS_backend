<?php

namespace App\Filament\Resources\Invoices;

use App\Filament\Resources\Invoices\Pages\ManageInvoices;
use App\Models\Invoice;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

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
                TextColumn::make('id')
                    ->label('Invoice number')
                    ->formatStateUsing(fn ($state): string => 'INV-'.str_pad((string) $state, 6, '0', STR_PAD_LEFT))
                    ->sortable(),
                TextColumn::make('plan.name')->label('Plan')->default('—'),
                TextColumn::make('amount')
                    ->formatStateUsing(fn ($state): string => '₱ '.number_format((float) $state, 2))
                    ->sortable(),
                TextColumn::make('billing_cycle')->badge(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'simulated' ? 'Pending (simulated)' : ucfirst($state))
                    ->color(fn (string $state): string => match ($state) {
                        'paid' => 'success',
                        'failed' => 'danger',
                        'pending' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('created_at')->label('Issued date')->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    'paid' => 'Paid',
                    'failed' => 'Failed',
                    'pending' => 'Pending',
                    'simulated' => 'Pending (simulated)',
                ]),
                SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->options(fn (): array => Tenant::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable(),
            ])
            ->recordActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageInvoices::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([TenantScope::class])
            ->with(['tenant', 'plan']);
    }
}
