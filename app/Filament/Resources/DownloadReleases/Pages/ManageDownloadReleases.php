<?php

namespace App\Filament\Resources\DownloadReleases\Pages;

use App\Filament\Resources\DownloadReleases\DownloadReleaseResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageDownloadReleases extends ManageRecords
{
    protected static string $resource = DownloadReleaseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
