<?php

namespace App\Filament\Resources\Plans;

use App\Filament\Resources\Plans\Pages\ManagePlans;
use App\Models\Plan;
use App\Models\Scopes\TenantScope;
use App\Models\Subscription;
use App\Support\StoreArchetypes;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PlanResource extends Resource
{
    protected static ?string $model = Plan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static string|\UnitEnum|null $navigationGroup = 'Billing';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(100),
                TextInput::make('slug')->required()->alphaDash()->unique(ignoreRecord: true)->maxLength(100),
                TextInput::make('monthly_price')->numeric()->minValue(0)->step(0.01)->prefix('₱')->required(),
                TextInput::make('annual_price')->numeric()->minValue(0)->step(0.01)->prefix('₱')->required(),
                TextInput::make('max_users')->numeric()->integer()->minValue(1)->nullable()
                    ->helperText('Leave blank for unlimited staff.'),
                TextInput::make('max_records_per_month')->numeric()->integer()->minValue(0)->required(),
                TextInput::make('max_storage_mb')->numeric()->integer()->minValue(1)->required(),
                TextInput::make('max_api_calls_per_day')->numeric()->integer()->minValue(0)->required(),
                Select::make('reports_level')->options(['basic' => 'Basic', 'full' => 'Full'])->required(),
                TextInput::make('support_tier')->required()->maxLength(100),
                TextInput::make('uptime_sla')->required()->maxLength(100),
                TextInput::make('trial_days')->numeric()->integer()->minValue(0)->required(),
                CheckboxList::make('limits_json.modules')
                    ->label('Available store modules')
                    ->options(StoreArchetypes::moduleOptions())
                    ->columns(2)
                    ->helperText('Tenants can enable only the modules included in their current plan.'),
                Toggle::make('is_active')->default(true)->required(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('slug')->searchable(),
                TextColumn::make('monthly_price')
                    ->label('Monthly')
                    ->formatStateUsing(fn ($state, Plan $record): string => self::priceLabel($record, $state))
                    ->sortable(),
                TextColumn::make('annual_price')
                    ->label('Annual')
                    ->formatStateUsing(fn ($state, Plan $record): string => self::priceLabel($record, $state))
                    ->sortable(),
                TextColumn::make('max_users')->label('Staff limit')->formatStateUsing(
                    fn ($state): string => $state === null ? 'Unlimited' : (string) $state,
                ),
                TextColumn::make('max_records_per_month')->label('Monthly sales limit')->sortable(),
                TextColumn::make('max_storage_mb')->label('Storage (MB)')->sortable(),
                TextColumn::make('max_api_calls_per_day')->label('API calls/day')->sortable(),
                TextColumn::make('reports_level')->badge(),
                TextColumn::make('support_tier'),
                TextColumn::make('uptime_sla'),
                TextColumn::make('trial_days')->label('Trial days'),
                TextColumn::make('is_active')->label('Active')->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Active' : 'Inactive')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Active status'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (Plan $record): bool => ! Subscription::withoutGlobalScope(TenantScope::class)
                        ->where('plan_id', $record->id)
                        ->exists()),
            ])
            ->defaultSort('monthly_price');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePlans::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes([TenantScope::class]);
    }

    private static function priceLabel(Plan $record, mixed $state): string
    {
        if (! in_array($record->slug, ['free', 'standard', 'premium'], true)) {
            return 'Not a Cloud subscription';
        }

        return '₱ '.number_format((float) $state, 2);
    }
}
