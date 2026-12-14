<?php

namespace App\Filament\Resources\DownloadReleases;

use App\Filament\Resources\DownloadReleases\Pages\ManageDownloadReleases;
use App\Models\DownloadRelease;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DownloadReleaseResource extends Resource
{
    protected static ?string $model = DownloadRelease::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowDownTray;

    protected static string|\UnitEnum|null $navigationGroup = 'Platform';

    protected static ?string $navigationLabel = 'App Downloads';

    protected static ?string $modelLabel = 'app release';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->default('CA-POS Android App')
                    ->required()
                    ->maxLength(255),
                TextInput::make('version')
                    ->required()
                    ->maxLength(60)
                    ->regex('/^[A-Za-z0-9][A-Za-z0-9._+-]*$/')
                    ->unique(ignoreRecord: true),
                Textarea::make('release_notes')
                    ->rows(4)
                    ->maxLength(5000)
                    ->columnSpanFull(),
                FileUpload::make('apk_path')
                    ->label('Android APK')
                    ->disk('local')
                    ->directory('release-downloads')
                    ->visibility('private')
                    ->acceptedFileTypes(['application/vnd.android.package-archive', 'application/zip'])
                    ->maxSize(256000)
                    ->required()
                    ->downloadable()
                    ->helperText('Upload a signed, verified APK. Maximum size: 250 MiB.'),
                FileUpload::make('zip_path')
                    ->label('ZIP package (optional)')
                    ->disk('local')
                    ->directory('release-downloads')
                    ->visibility('private')
                    ->acceptedFileTypes(['application/zip', 'application/x-zip-compressed'])
                    ->maxSize(256000)
                    ->downloadable()
                    ->helperText('Optional companion package. Maximum size: 250 MiB.'),
                Toggle::make('is_published')
                    ->label('Published to clients')
                    ->default(false)
                    ->helperText('Only publish after verifying the release files and version.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('version')->searchable()->sortable(),
                TextColumn::make('is_published')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Published' : 'Draft')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('apk_size_bytes')->label('APK')->formatStateUsing(
                    fn (?int $state): string => $state === null ? 'Missing' : number_format($state / 1048576, 1).' MB',
                ),
                TextColumn::make('zip_size_bytes')->label('ZIP')->formatStateUsing(
                    fn (?int $state): string => $state === null ? 'Missing' : number_format($state / 1048576, 1).' MB',
                ),
                TextColumn::make('published_at')->dateTime()->sortable()->placeholder('—'),
                TextColumn::make('created_at')->dateTime()->sortable()->toggleable(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->requiresConfirmation(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageDownloadReleases::route('/'),
        ];
    }
}
