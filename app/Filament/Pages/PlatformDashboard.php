<?php

namespace App\Filament\Pages;

use App\Filament\Resources\DownloadReleases\DownloadReleaseResource;
use App\Filament\Resources\Plans\PlanResource;
use App\Filament\Resources\Tenants\TenantResource;
use Filament\Actions\Action;
use Filament\Pages\Dashboard;
use Filament\Support\Icons\Heroicon;

class PlatformDashboard extends Dashboard
{
    protected static string $routePath = '/dashboard';

    protected static ?string $navigationLabel = 'Overview';

    protected static ?string $title = 'Platform overview';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('manageTenants')
                ->label('Manage tenants')
                ->icon(Heroicon::OutlinedBuildingStorefront)
                ->url(TenantResource::getUrl()),
            Action::make('managePlans')
                ->label('Manage plans')
                ->icon(Heroicon::OutlinedCreditCard)
                ->url(PlanResource::getUrl()),
            Action::make('manageDownloads')
                ->label('App downloads')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->url(DownloadReleaseResource::getUrl()),
        ];
    }
}
