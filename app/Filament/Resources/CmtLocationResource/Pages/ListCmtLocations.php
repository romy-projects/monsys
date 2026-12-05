<?php

namespace App\Filament\Resources\CmtLocationResource\Pages;

use App\Filament\Resources\CmtLocationResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCmtLocations extends ListRecords
{
    protected static string $resource = CmtLocationResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
